<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Salon;
use App\Models\StockItem;
use App\Models\User;
use App\Services\OrderPaymentSettlementService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

class OrderPaymentSettlementConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_simultaneous_replay_consumes_stock_once(): void
    {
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

        [$payment, $order, $stock] =
            $this->orderScenario();

        $directory = storage_path(
            'framework/testing/order-payment-concurrency-'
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
                        $payment->id,
                        $readyFiles[$index],
                        $startFile,
                        $resultFiles[$index]
                    );
                }

                $pids[] = $pid;
            }

            $this->waitUntilReady($readyFiles);

            touch($startFile);

            $statuses = [];

            foreach ($pids as $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                $statuses[] = $status;
            }

            DB::purge();
            DB::reconnect();

            $results = array_map(
                fn (string $file): array => $this->readResult(
                    $file
                ),
                $resultFiles
            );

            foreach ($statuses as $status) {
                $this->assertTrue(
                    pcntl_wifexited($status),
                    'Un processus enfant ne s est pas terminé '
                    .'normalement.'
                );

                $this->assertSame(
                    0,
                    pcntl_wexitstatus($status),
                    json_encode(
                        $results,
                        JSON_PRETTY_PRINT
                    )
                );
            }

            $this->assertTrue($results[0]['ok']);
            $this->assertTrue($results[1]['ok']);

            $settledFlags = [
                $results[0]['newly_settled'],
                $results[1]['newly_settled'],
            ];

            sort($settledFlags);

            $this->assertSame(
                [false, true],
                $settledFlags
            );

            $payment->refresh();
            $order->refresh();
            $stock->refresh();

            $this->assertSame('paid', $payment->status);
            $this->assertNotNull($payment->paid_at);
            $this->assertSame('paid', $order->status);
            $this->assertSame(8, $stock->current_stock);
        } finally {
            DB::purge();
            DB::reconnect();

            foreach (
                array_merge(
                    [$startFile],
                    $readyFiles,
                    $resultFiles
                ) as $file
            ) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    private function runWorker(
        int $paymentId,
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
                        'Le signal de départ n a pas été reçu.'
                    );
                }

                usleep(10000);
            }

            $payment = Payment::query()
                ->findOrFail($paymentId);

            $result = app(
                OrderPaymentSettlementService::class
            )->markPaid($payment);

            file_put_contents(
                $resultFile,
                json_encode([
                    'ok' => true,
                    'newly_settled' => (
                        $result['newly_settled']
                    ),
                ], JSON_THROW_ON_ERROR)
            );

            DB::disconnect();

            exit(0);
        } catch (Throwable $throwable) {
            file_put_contents(
                $resultFile,
                json_encode([
                    'ok' => false,
                    'exception' => get_class($throwable),
                    'message' => $throwable->getMessage(),
                ], JSON_THROW_ON_ERROR)
            );

            DB::disconnect();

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
            $allReady = true;

            foreach ($readyFiles as $file) {
                if (!is_file($file)) {
                    $allReady = false;
                    break;
                }
            }

            if ($allReady) {
                return;
            }

            if (microtime(true) >= $deadline) {
                $this->fail(
                    'Les processus enfants ne sont pas prêts.'
                );
            }

            usleep(10000);
        }
    }

    private function readResult(
        string $file
    ): array {
        $this->assertFileExists($file);

        $content = file_get_contents($file);

        $this->assertIsString($content);

        return json_decode(
            $content,
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    private function orderScenario(): array
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Concurrent Order Client',
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => 'client',
        ]);

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients reguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $client = Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'first_name' => 'Concurrent',
            'last_name' => 'Order Client',
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $order = new Order();
        $order->id = (string) Str::uuid();
        $order->salon_id = $salon->id;
        $order->reference = 'CONCURRENT-ORDER-'
            .Str::upper(Str::random(12));
        $order->total_price = 2000;
        $order->status = 'pending';
        $order->user_id = $user->id;
        $order->save();

        $stock = new StockItem();
        $stock->salon_id = $salon->id;
        $stock->name = 'Concurrent callback stock';
        $stock->description = 'Concurrency test';
        $stock->sku = 'CONCURRENT-SKU-'
            .Str::upper(Str::random(12));
        $stock->current_stock = 10;
        $stock->min_stock = 3;
        $stock->unit = 'pcs';
        $stock->unit_price = 1000;
        $stock->is_active = true;
        $stock->status = 'actif';
        $stock->save();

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
                'CONCURRENT-ORDER-PAYMENT-'.Str::uuid()
            ),
            'details' => [],
        ]);

        return [$payment, $order, $stock];
    }
}
