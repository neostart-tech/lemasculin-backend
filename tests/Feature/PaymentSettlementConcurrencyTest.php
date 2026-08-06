<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use App\Services\PaymentSettlementService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Throwable;

class PaymentSettlementConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private Salon $salon;
    private Client $client;
    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped(
                'The pcntl extension is required.'
            );
        }

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped(
                'This concurrency test requires MySQL.'
            );
        }

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Concurrency Client',
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => 'client',
        ]);

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $this->client = Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $user->id,
            'first_name' => 'Concurrency',
            'last_name' => 'Client',
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Concurrency '.Str::random(10),
            'description' => 'Payment concurrency',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Concurrency',
            'last_name' => 'Employee',
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $this->reservation = Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => now()->addDays(10),
            'status' => 'pending',
            'notes' => 'Payment concurrency',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }

    public function test_simultaneous_replay_of_same_payment_is_idempotent(): void
    {
        $payment = $this->payment(900);

        $results = $this->runConcurrentSettlements([
            $payment->id,
            $payment->id,
        ]);

        $this->assertSame(
            ['paid', 'paid'],
            collect($results)
                ->pluck('outcome')
                ->sort()
                ->values()
                ->all()
        );

        $payment->refresh();
        $this->reservation->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(
            '900.00',
            $this->reservation->deposit_paid_amount
        );

        $this->assertSame(
            1,
            Payment::query()
                ->whereKey($payment->id)
                ->where('status', 'paid')
                ->count()
        );
    }

    public function test_concurrent_deposits_cannot_exceed_required_amount(): void
    {
        $first = $this->payment(1500);
        $second = $this->payment(1500);

        $results = $this->runConcurrentSettlements([
            $first->id,
            $second->id,
        ]);

        $this->assertSame(
            ['paid', 'validation'],
            collect($results)
                ->pluck('outcome')
                ->sort()
                ->values()
                ->all()
        );

        $this->reservation->refresh();

        $this->assertSame(
            '1500.00',
            $this->reservation->deposit_paid_amount
        );

        $this->assertSame(
            1,
            Payment::query()
                ->whereIn('id', [$first->id, $second->id])
                ->where('status', 'paid')
                ->count()
        );

        $this->assertSame(
            1,
            Payment::query()
                ->whereIn('id', [$first->id, $second->id])
                ->where('status', 'pending')
                ->count()
        );

        $this->assertSame(
            '1500.00',
            number_format(
                (float) Payment::query()
                    ->whereIn(
                        'id',
                        [$first->id, $second->id]
                    )
                    ->where('status', 'paid')
                    ->sum('amount'),
                2,
                '.',
                ''
            )
        );
    }

    private function payment(
        float|int $amount
    ): Payment {
        return Payment::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'order_id' => null,
            'amount' => $amount,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => 'CONCURRENT-'.Str::uuid(),
            'details' => [],
        ]);
    }

    private function runConcurrentSettlements(
        array $paymentIds
    ): array {
        $token = (string) Str::uuid();
        $startFile = sys_get_temp_dir()
            ."/payment-settlement-start-{$token}";

        $children = [];
        $resultFiles = [];

        DB::disconnect();

        try {
            foreach ($paymentIds as $index => $paymentId) {
                $resultFile = sys_get_temp_dir()
                    ."/payment-settlement-result-"
                    .$token
                    ."-{$index}.json";

                $pid = pcntl_fork();

                if ($pid === -1) {
                    throw new \RuntimeException(
                        'Unable to fork settlement process.'
                    );
                }

                if ($pid === 0) {
                    $this->runSettlementChild(
                        (int) $paymentId,
                        $startFile,
                        $resultFile
                    );
                }

                $children[] = $pid;
                $resultFiles[] = $resultFile;
            }

            usleep(150000);
            touch($startFile);

            foreach ($children as $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);

                $this->assertTrue(
                    pcntl_wifexited($status),
                    "Child process {$pid} did not exit normally."
                );

                $this->assertSame(
                    0,
                    pcntl_wexitstatus($status),
                    "Child process {$pid} failed."
                );
            }

            DB::reconnect();

            return array_map(
                function (string $resultFile): array {
                    $this->assertFileExists($resultFile);

                    $decoded = json_decode(
                        file_get_contents($resultFile),
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    );

                    $this->assertIsArray($decoded);

                    if (($decoded['outcome'] ?? null) === 'error') {
                        $this->fail(
                            ($decoded['class'] ?? 'Unknown error')
                            .': '
                            .($decoded['message'] ?? '')
                        );
                    }

                    return $decoded;
                },
                $resultFiles
            );
        } finally {
            DB::disconnect();
            DB::reconnect();

            @unlink($startFile);

            foreach ($resultFiles as $resultFile) {
                @unlink($resultFile);
            }
        }
    }

    private function runSettlementChild(
        int $paymentId,
        string $startFile,
        string $resultFile
    ): never {
        try {
            DB::purge();
            DB::reconnect();

            DB::statement(
                'SET SESSION innodb_lock_wait_timeout = 5'
            );

            $deadline = microtime(true) + 10;

            while (!file_exists($startFile)) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException(
                        'Concurrency barrier timed out.'
                    );
                }

                usleep(1000);
            }

            $payment = Payment::query()
                ->findOrFail($paymentId);

            $settled = app(
                PaymentSettlementService::class
            )->markPaid($payment);

            $result = [
                'outcome' => 'paid',
                'payment_id' => $settled->id,
                'status' => $settled->status,
            ];
        } catch (ValidationException $exception) {
            $result = [
                'outcome' => 'validation',
                'payment_id' => $paymentId,
                'errors' => array_keys(
                    $exception->errors()
                ),
            ];
        } catch (Throwable $exception) {
            $result = [
                'outcome' => 'error',
                'payment_id' => $paymentId,
                'class' => $exception::class,
                'message' => $exception->getMessage(),
            ];
        }

        file_put_contents(
            $resultFile,
            json_encode(
                $result,
                JSON_THROW_ON_ERROR
            )
        );

        DB::disconnect();

        exit(
            ($result['outcome'] ?? null) === 'error'
                ? 1
                : 0
        );
    }
}
