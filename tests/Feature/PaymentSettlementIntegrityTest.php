<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use App\Services\PaymentSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentSettlementIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private User $clientUser;
    private Client $client;
    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->clientUser = $this->user('client');
        $this->client = $this->client(
            $this->clientUser,
            'Primary'
        );

        $this->reservation = $this->reservation(
            $this->client
        );
    }

    public function test_payment_without_target_rolls_back(): void
    {
        $payment = $this->payment([
            'reservation_id' => null,
            'order_id' => null,
        ]);

        $this->assertSettlementRejected($payment);

        $this->assertPaymentUnchanged($payment);
        $this->assertDepositPaid('0.00');
    }

    public function test_payment_with_two_targets_rolls_back(): void
    {
        $order = $this->order();

        $payment = $this->payment([
            'order_id' => $order->id,
        ]);

        $this->assertSettlementRejected($payment);

        $this->assertPaymentUnchanged($payment);
        $this->assertDepositPaid('0.00');
    }

    public function test_reservation_client_mismatch_rolls_back(): void
    {
        $otherUser = $this->user('client');
        $otherClient = $this->client(
            $otherUser,
            'Other'
        );

        $payment = $this->payment([
            'client_id' => $otherClient->id,
        ]);

        $this->assertSettlementRejected($payment);

        $this->assertPaymentUnchanged($payment);
        $this->assertDepositPaid('0.00');
    }

    public function test_refunded_payment_cannot_be_paid_again(): void
    {
        $payment = $this->payment([
            'status' => 'refunded',
            'paid_at' => null,
        ]);

        $this->assertSettlementRejected($payment);

        $payment->refresh();

        $this->assertSame('refunded', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertDepositPaid('0.00');
    }

    public function test_refunded_payment_cannot_be_marked_failed(): void
    {
        $payment = $this->payment([
            'status' => 'refunded',
            'paid_at' => null,
        ]);

        try {
            $this->settlement()->markFailed($payment);
            $this->fail(
                'A refunded payment must remain terminal.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'status',
                $exception->errors()
            );
        }

        $payment->refresh();

        $this->assertSame('refunded', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertDepositPaid('0.00');
    }

    public function test_stale_full_reservation_payment_is_rejected(): void
    {
        $this->payment([
            'amount' => 5000,
            'purpose' => 'full',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $pending = $this->payment([
            'amount' => 5000,
            'purpose' => 'full',
        ]);

        $this->assertSettlementRejected(
            $pending,
            'amount'
        );

        $this->assertPaymentUnchanged($pending);
    }

    public function test_stale_balance_payment_is_rejected(): void
    {
        $this->payment([
            'amount' => 2000,
            'purpose' => 'deposit',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->payment([
            'amount' => 3000,
            'purpose' => 'balance',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $pending = $this->payment([
            'amount' => 3000,
            'purpose' => 'balance',
        ]);

        $this->assertSettlementRejected(
            $pending,
            'amount'
        );

        $this->assertPaymentUnchanged($pending);
    }

    public function test_stale_full_order_payment_is_rejected(): void
    {
        $order = $this->order();

        $this->payment([
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => 5000,
            'purpose' => 'full',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $pending = $this->payment([
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => 5000,
            'purpose' => 'full',
        ]);

        $this->assertSettlementRejected(
            $pending,
            'amount'
        );

        $this->assertPaymentUnchanged($pending);
    }

    public function test_failed_payment_can_later_be_paid(): void
    {
        $payment = $this->payment([
            'amount' => 500,
            'purpose' => 'deposit',
            'status' => 'failed',
            'paid_at' => null,
        ]);

        $settled = $this->settlement()->markPaid(
            $payment
        );

        $this->assertSame('paid', $settled->status);
        $this->assertNotNull($settled->paid_at);
        $this->assertDepositPaid('500.00');
    }

    private function assertSettlementRejected(
        Payment $payment,
        string $field = 'payment'
    ): void {
        try {
            $this->settlement()->markPaid($payment);
            $this->fail(
                'The invalid settlement should be rejected.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                $field,
                $exception->errors()
            );
        }
    }

    private function assertPaymentUnchanged(
        Payment $payment
    ): void {
        $payment->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->paid_at);
    }

    private function assertDepositPaid(
        string $expected
    ): void {
        $this->reservation->refresh();

        $this->assertSame(
            $expected,
            $this->reservation->deposit_paid_amount
        );
    }

    private function settlement(): PaymentSettlementService
    {
        return app(PaymentSettlementService::class);
    }

    private function payment(
        array $overrides = []
    ): Payment {
        return Payment::query()->create(array_merge([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'order_id' => null,
            'amount' => 500,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => 'INTEGRITY-'.Str::uuid(),
            'details' => [],
        ], $overrides));
    }

    private function reservation(
        Client $client
    ): Reservation {
        $service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Settlement integrity '.Str::random(8),
            'description' => 'Settlement integrity',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Settlement',
            'last_name' => 'Integrity',
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'position' => 'staff',
            'is_active' => true,
        ]);

        return Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => now()->addDays(10),
            'status' => 'pending',
            'notes' => 'Settlement integrity',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }

    private function order(): Order
    {
        return Order::query()->create([
            'id' => (string) Str::uuid(),
            'salon_id' => $this->salon->id,
            'reference' => 'CMD-'.Str::upper(
                Str::random(14)
            ),
            'total_price' => 5000,
            'status' => 'pending',
            'user_id' => $this->clientUser->id,
        ]);
    }

    private function user(string $role): User
    {
        return User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
        ]);
    }

    private function client(
        User $user,
        string $prefix
    ): Client {
        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        return Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $user->id,
            'first_name' => $prefix,
            'last_name' => 'Integrity',
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
