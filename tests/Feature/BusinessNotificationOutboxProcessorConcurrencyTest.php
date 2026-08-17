<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\NotificationOutbox;
use App\Models\Salon;
use App\Services\Notifications\BusinessNotificationOutboxProcessor;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

class BusinessNotificationOutboxProcessorConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private Salon $salon;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !function_exists('pcntl_fork')
            || !function_exists('pcntl_waitpid')
        ) {
            $this->markTestSkipped(
                'L extension pcntl est requise.'
            );
        }

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped(
                'Ce test de concurrence requiert MySQL.'
            );
        }

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        config()->set([
            'business_notifications.max_attempts' => 3,
            'business_notifications.retry_seconds' => 60,
            'business_notifications.processing_timeout_seconds'
                => 300,
            'business_notifications.whatsapp.payment_received.template_name'
                => 'payment_received',
            'business_notifications.whatsapp.payment_received.language'
                => 'fr',
        ]);
    }

    public function test_two_processors_deliver_same_pending_row_only_once(): void
    {
        $entry = $this->outbox();

        $result = $this->runConcurrentProcessors(
            (string) $entry->id
        );

        $this->assertSame(
            [0, 1],
            $result['processed_counts']
        );

        $this->assertSame(
            1,
            $result['delivery_count']
        );

        $entry->refresh();

        $this->assertSame(
            'sent',
            $entry->status
        );

        $this->assertSame(
            1,
            $entry->attempts
        );

        $this->assertNotNull(
            $entry->sent_at
        );

        $this->assertNull(
            $entry->processing_at
        );
    }

    public function test_two_processors_recover_same_stale_row_and_deliver_it_only_once(): void
    {
        $entry = $this->outbox();

        $entry->forceFill([
            'status' => 'processing',
            'attempts' => 1,
            'processing_at' => now()->subMinutes(10),
            'available_at' => now()->subMinutes(10),
        ])->save();

        $result = $this->runConcurrentProcessors(
            (string) $entry->id
        );

        $this->assertSame(
            [0, 1],
            $result['processed_counts']
        );

        $this->assertSame(
            1,
            $result['delivery_count']
        );

        $entry->refresh();

        $this->assertSame(
            'sent',
            $entry->status
        );

        $this->assertSame(
            2,
            $entry->attempts
        );

        $this->assertNotNull(
            $entry->sent_at
        );

        $this->assertNull(
            $entry->processing_at
        );
    }

    /**
     * @return array{
     *     processed_counts: array<int, int>,
     *     delivery_count: int
     * }
     */
    private function runConcurrentProcessors(
        string $outboxId
    ): array {
        $directory = storage_path(
            'framework/testing/outbox-processor-concurrency-'
            .Str::uuid()
        );

        if (!mkdir($directory, 0777, true)) {
            $this->fail(
                'Impossible de créer le dossier temporaire.'
            );
        }

        $startFile = $directory.'/start';

        $deliveryFile = $directory.'/deliveries.log';

        $readyFiles = [
            $directory.'/ready-1',
            $directory.'/ready-2',
        ];

        $resultFiles = [
            $directory.'/result-1.json',
            $directory.'/result-2.json',
        ];

        DB::disconnect();

        $pids = [];

        try {
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();

                if ($pid === -1) {
                    $this->fail(
                        'Impossible de créer un processus enfant.'
                    );
                }

                if ($pid === 0) {
                    $this->runWorker(
                        $outboxId,
                        $readyFiles[$index],
                        $startFile,
                        $resultFiles[$index],
                        $deliveryFile
                    );
                }

                $pids[] = $pid;
            }

            $this->waitUntilReady(
                $readyFiles
            );

            touch($startFile);

            $statuses = [];

            foreach ($pids as $pid) {
                $status = 0;

                pcntl_waitpid(
                    $pid,
                    $status
                );

                $statuses[] = $status;
            }

            DB::purge();
            DB::reconnect();

            foreach ($statuses as $status) {
                $this->assertTrue(
                    pcntl_wifexited($status),
                    'Un processus enfant ne s est pas terminé normalement.'
                );

                $this->assertSame(
                    0,
                    pcntl_wexitstatus($status),
                    'Un processus enfant a retourné un code d erreur.'
                );
            }

            $processedCounts = [];

            foreach ($resultFiles as $file) {
                $result = $this->readResult(
                    $file
                );

                $this->assertTrue(
                    (bool) ($result['ok'] ?? false),
                    (string) (
                        $result['error']
                        ?? 'Worker en erreur.'
                    )
                );

                $processedCounts[] = (int) (
                    $result['processed']
                    ?? -1
                );
            }

            sort($processedCounts);

            $deliveryCount = 0;

            if (is_file($deliveryFile)) {
                $lines = file(
                    $deliveryFile,
                    FILE_IGNORE_NEW_LINES
                    | FILE_SKIP_EMPTY_LINES
                );

                $deliveryCount = is_array($lines)
                    ? count($lines)
                    : 0;
            }

            return [
                'processed_counts' => $processedCounts,
                'delivery_count' => $deliveryCount,
            ];
        } finally {
            DB::purge();
            DB::reconnect();

            $this->removeDirectory(
                $directory
            );
        }
    }

    private function runWorker(
        string $outboxId,
        string $readyFile,
        string $startFile,
        string $resultFile,
        string $deliveryFile
    ): never {
        try {
            DB::purge();
            DB::reconnect();

            touch($readyFile);

            $deadline = microtime(true) + 15;

            while (!is_file($startFile)) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException(
                        'Timeout en attente du signal de départ.'
                    );
                }

                usleep(10000);
            }

            $provider =
                new SharedFileBusinessWhatsAppProvider(
                    $deliveryFile
                );

            $processor =
                new BusinessNotificationOutboxProcessor(
                    $provider
                );

            $processed = $processor->processDue(1);

            file_put_contents(
                $resultFile,
                json_encode(
                    [
                        'ok' => true,
                        'processed' => $processed,
                        'outbox_id' => $outboxId,
                    ],
                    JSON_THROW_ON_ERROR
                )
            );

            exit(0);
        } catch (Throwable $exception) {
            file_put_contents(
                $resultFile,
                json_encode(
                    [
                        'ok' => false,
                        'error' => $exception::class,
                    ],
                    JSON_THROW_ON_ERROR
                )
            );

            exit(1);
        }
    }

    /**
     * @param array<int, string> $readyFiles
     */
    private function waitUntilReady(
        array $readyFiles
    ): void {
        $deadline = microtime(true) + 15;

        while (true) {
            $ready = true;

            foreach ($readyFiles as $file) {
                if (!is_file($file)) {
                    $ready = false;
                    break;
                }
            }

            if ($ready) {
                return;
            }

            if (microtime(true) >= $deadline) {
                $this->fail(
                    'Timeout en attente des workers.'
                );
            }

            usleep(10000);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readResult(
        string $file
    ): array {
        if (!is_file($file)) {
            return [
                'ok' => false,
                'error' => 'Résultat worker absent.',
            ];
        }

        $decoded = json_decode(
            (string) file_get_contents($file),
            true
        );

        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'error' => 'Résultat worker invalide.',
            ];
        }

        return $decoded;
    }

    private function removeDirectory(
        string $directory
    ): void {
        if (!is_dir($directory)) {
            return;
        }

        $files = glob(
            $directory.'/*'
        );

        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        @rmdir($directory);
    }

    private function outbox(): NotificationOutbox
    {
        return NotificationOutbox::query()->create([
            'salon_id' => $this->salon->id,
            'event_type' => 'payment.received',
            'aggregate_type' => 'payment',
            'aggregate_id' => 'processor-concurrency-payment',
            'recipient_type' => 'user',
            'recipient_id' => '123',
            'channel' => 'whatsapp',
            'destination' => '+22890123456',
            'payload' => [
                'payment_id' => 'processor-concurrency-payment',
                'reservation_id' => 'processor-concurrency-reservation',
                'amount' => '500.00',
                'purpose' => 'deposit',
            ],
            'deduplication_key' => (
                'processor-concurrency-'
                .Str::uuid()
            ),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now()->subSecond(),
            'processing_at' => null,
            'sent_at' => null,
            'failed_at' => null,
            'last_error' => null,
        ]);
    }
}

final class SharedFileBusinessWhatsAppProvider implements WhatsAppProviderInterface
{
    public function __construct(
        private readonly string $deliveryFile
    ) {
    }

    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components = []
    ): string {
        $written = file_put_contents(
            $this->deliveryFile,
            json_encode(
                [
                    'recipient' => $recipient,
                    'template_name' => $templateName,
                    'language' => $language,
                ],
                JSON_THROW_ON_ERROR
            ).PHP_EOL,
            FILE_APPEND | LOCK_EX
        );

        if ($written === false) {
            throw new \RuntimeException(
                'Impossible de tracer la livraison simulée.'
            );
        }

        usleep(150000);

        return 'wamid.processor-concurrency-test';
    }
}
