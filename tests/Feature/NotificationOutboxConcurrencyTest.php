<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\NotificationOutbox;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use App\Models\StockItem;
use App\Models\User;
use App\Services\OrderPaymentSettlementService;
use App\Services\PaymentSettlementService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

class NotificationOutboxConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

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
    }

    public function test_simultaneous_reservation_payment_replay_creates_one_outbox_delivery(): void
    {
        [$payment, $reservation] =
            $this->reservationScenario();

        $results = $this->runConcurrentWorkers(
            'reservation',
            (string) $payment->id
        );

        foreach ($results as $result) {
            $this->assertTrue(
                (bool) ($result['ok'] ?? false),
                (string) ($result['error'] ?? 'Worker en erreur.')
            );
        }

        $payment->refresh();
        $reservation->refresh();

        $this->assertSame(
            'paid',
            $payment->status
        );

        $this->assertSame(
            '500.00',
            (string) $reservation->deposit_paid_amount
        );

        $this->assertSame(
            1,
            NotificationOutbox::query()
                ->where('aggregate_type', 'payment')
                ->where(
                    'aggregate_id',
                    (string) $payment->id
                )
                ->where('channel', 'email')
                ->where(
                    'deduplication_key',
                    "payment:{$payment->id}:customer:email"
                )
                ->count()
        );
    }

    public function test_simultaneous_order_payment_replay_consumes_stock_once_and_creates_one_outbox_delivery(): void
    {
        [$payment, $order, $stock] =
            $this->orderScenario();

        $results = $this->runConcurrentWorkers(
            'order',
            (string) $payment->id
        );

        foreach ($results as $result) {
            $this->assertTrue(
                (bool) ($result['ok'] ?? false),
                (string) ($result['error'] ?? 'Worker en erreur.')
            );
        }

        $payment->refresh();
        $order->refresh();
        $stock->refresh();

        $this->assertSame(
            'paid',
            $payment->status
        );

        $this->assertSame(
            'paid',
            $order->status
        );

        $this->assertSame(
            8,
            $stock->current_stock
        );

        $this->assertSame(
            1,
            NotificationOutbox::query()
                ->where('aggregate_type', 'order')
                ->where(
                    'aggregate_id',
                    (string) $order->id
                )
                ->where('channel', 'email')
                ->where(
                    'deduplication_key',
                    "order:{$order->id}:customer:email"
                )
                ->count()
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function runConcurrentWorkers(
        string $mode,
        string $paymentId
    ): array {
        $directory = storage_path(
            'framework/testing/outbox-concurrency-'
            .Str::uuid()
        );

        if (!mkdir($directory, 0777, true)) {
            $this->fail(
                'Impossible de créer le dossier temporaire.'
            );
        }

        $startFile = $directory.'/start';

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
                        $mode,
                        $paymentId,
                        $readyFiles[$index],
                        $startFile,
                        $resultFiles[$index]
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

            return array_map(
                fn (string $file): array => (
                    $this->readResult($file)
                ),
                $resultFiles
            );
        } finally {
            DB::purge();
            DB::reconnect();

            $this->removeDirectory(
                $directory
            );
        }
    }

    private function runWorker(
        string $mode,
        string $paymentId,
        string $readyFile,
        string $startFile,
        string $resultFile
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

            $payment = Payment::query()
                ->findOrFail($paymentId);

            if ($mode === 'reservation') {
                $settled = app(
                    PaymentSettlementService::class
                )->markPaid($payment);

                $result = [
                    'ok' => true,
                    'status' => $settled->status,
                ];
            } elseif ($mode === 'order') {
                $settled = app(
                    OrderPaymentSettlementService::class
                )->markPaid($payment);

                $result = [
                    'ok' => true,
                    'status' => $settled['payment']->status,
                    'newly_settled' => (
                        $settled['newly_settled']
                    ),
                ];
            } else {
                throw new \RuntimeException(
                    'Mode de worker inconnu.'
                );
            }

            file_put_contents(
                $resultFile,
                json_encode(
                    $result,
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

    /**
     * @return array{0: Payment, 1: Reservation}
     */
    private function reservationScenario(): array
    {
        [$salon, $user, $client] =
            $this->identityScenario(
                'reservation'
            );

        $service = Service::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Outbox reservation '.Str::random(8),
            'description' => 'Outbox concurrency',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => 'Outbox',
            'last_name' => 'Concurrency',
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $reservation = Reservation::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => now()->addDays(10),
            'status' => 'pending',
            'notes' => 'Outbox concurrency',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);

        $payment = Payment::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'reservation_id' => $reservation->id,
            'order_id' => null,
            'amount' => 500,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => (
                'OUTBOX-RES-'.Str::uuid()
            ),
            'details' => [],
        ]);

        return [
            $payment,
            $reservation,
        ];
    }

    /**
     * @return array{0: Payment, 1: Order, 2: StockItem}
     */
    private function orderScenario(): array
    {
        [$salon, $user, $client] =
            $this->identityScenario(
                'order'
            );

        $order = Order::query()->create([
            'id' => (string) Str::uuid(),
            'salon_id' => $salon->id,
            'reference' => (
                'OUTBOX-CMD-'.Str::upper(
                    Str::random(14)
                )
            ),
            'total_price' => 2000,
            'status' => 'pending',
            'user_id' => $user->id,
        ]);

        $stock = StockItem::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Outbox stock '.Str::random(8),
            'description' => 'Outbox concurrency stock',
            'sku' => 'OUTBOX-'.Str::upper(
                Str::random(14)
            ),
            'current_stock' => 10,
            'min_stock' => 3,
            'unit' => 'pcs',
            'unit_price' => 1000,
            'is_active' => true,
            'status' => 'actif',
        ]);

        $item = new OrderItem();
        $item->id = (string) Str::uuid();
        $item->order_id = $order->id;
        $item->stock_item_id = $stock->id;
        $item->quantity = 2;
        $item->unit_price = 1000;
        $item->save();

        $payment = Payment::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => 2000,
            'purpose' => 'full',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => (
                'OUTBOX-ORDER-'.Str::uuid()
            ),
            'details' => [],
        ]);

        return [
            $payment,
            $order,
            $stock,
        ];
    }

    /**
     * @return array{0: Salon, 1: User, 2: Client}
     */
    private function identityScenario(
        string $prefix
    ): array {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Outbox '.$prefix,
            'email' => (
                Str::uuid().'@example.test'
            ),
            'password' => Hash::make(
                'test-password'
            ),
            'role' => 'client',
            'active' => true,
        ]);

        $category = ClientCategory::query()
            ->firstOrCreate(
                [
                    'name' => 'Standard',
                ],
                [
                    'description' => 'Clients réguliers',
                    'discount_percentage' => 0,
                    'color' => '#9a6642',
                ]
            );

        $client = Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'first_name' => 'Outbox',
            'last_name' => ucfirst($prefix),
            'email' => $user->email,
            'email_normalized' => (
                $user->email_normalized
            ),
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'phone_normalized' => null,
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        return [
            $salon,
            $user,
            $client,
        ];
    }
}
