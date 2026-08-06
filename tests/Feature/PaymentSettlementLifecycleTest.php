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

class PaymentSettlementLifecycleTest extends TestCase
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

        $this->clientUser = $this->user(
            $this->salon,
            'client'
        );

        $this->client = $this->client(
            $this->salon,
            $this->clientUser,
            'Settlement'
        );

        $this->reservation = $this->reservation(
            $this->salon,
            $this->client,
            5000,
            2000
        );
    }

    public function test_pending_deposit_does_not_change_paid_deposit(): void
    {
        $this->payment([
            'amount' => 1000,
            'purpose' => 'deposit',
            'status' => 'pending',
        ]);

        $this->reservation->refresh();

        $this->assertSame(
            '0.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_marking_deposit_paid_updates_payment_and_reservation(): void
    {
        $payment = $this->payment([
            'amount' => 750,
            'purpose' => 'deposit',
            'status' => 'pending',
        ]);

        $settled = $this->settlement()->markPaid($payment);

        $this->assertSame('paid', $settled->status);
        $this->assertNotNull($settled->paid_at);

        $this->reservation->refresh();

        $this->assertSame(
            '750.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_marking_same_payment_paid_twice_is_idempotent(): void
    {
        $payment = $this->payment([
            'amount' => 900,
            'purpose' => 'deposit',
            'status' => 'pending',
        ]);

        $first = $this->settlement()->markPaid($payment);
        $firstPaidAt = $first->paid_at?->format('Y-m-d H:i:s.u');

        $second = $this->settlement()->markPaid(
            $payment->fresh()
        );

        $this->reservation->refresh();

        $this->assertSame(
            '900.00',
            $this->reservation->deposit_paid_amount
        );

        $this->assertSame(
            $firstPaidAt,
            $second->paid_at?->format('Y-m-d H:i:s.u')
        );
    }

    public function test_multiple_paid_deposits_are_summed(): void
    {
        $first = $this->payment([
            'amount' => 600,
            'purpose' => 'deposit',
        ]);

        $second = $this->payment([
            'amount' => 900,
            'purpose' => 'deposit',
        ]);

        $this->settlement()->markPaid($first);
        $this->settlement()->markPaid($second);

        $this->reservation->refresh();

        $this->assertSame(
            '1500.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_paid_deposit_total_is_capped_at_required_amount(): void
    {
        $first = $this->payment([
            'amount' => 1500,
            'purpose' => 'deposit',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->payment([
            'amount' => 1000,
            'purpose' => 'deposit',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->settlement()->markPaid($first);

        $this->reservation->refresh();

        $this->assertSame(
            '2000.00',
            $this->reservation->deposit_paid_amount
        );

        $this->assertSame(
            2,
            Payment::query()
                ->where('reservation_id', $this->reservation->id)
                ->where('status', 'paid')
                ->count()
        );
    }

    public function test_balance_and_full_payments_do_not_increase_deposit(): void
    {
        $deposit = $this->payment([
            'amount' => 1000,
            'purpose' => 'deposit',
        ]);

        $balance = $this->payment([
            'amount' => 2000,
            'purpose' => 'balance',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $full = $this->payment([
            'amount' => 2000,
            'purpose' => 'full',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->settlement()->markPaid($deposit);
        $this->settlement()->markPaid($balance);
        $this->settlement()->markPaid($full);

        $this->reservation->refresh();

        $this->assertSame(
            '1000.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_marking_paid_deposit_failed_recalculates_total(): void
    {
        $first = $this->payment([
            'amount' => 800,
            'purpose' => 'deposit',
        ]);

        $second = $this->payment([
            'amount' => 700,
            'purpose' => 'deposit',
        ]);

        $this->settlement()->markPaid($first);
        $this->settlement()->markPaid($second);
        $failed = $this->settlement()->markFailed(
            $first->fresh()
        );

        $this->assertSame('failed', $failed->status);
        $this->assertNull($failed->paid_at);

        $this->reservation->refresh();

        $this->assertSame(
            '700.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_unrelated_paid_payments_are_ignored(): void
    {
        $otherReservation = $this->reservation(
            $this->salon,
            $this->client,
            4000,
            1500
        );

        $this->payment([
            'reservation_id' => $otherReservation->id,
            'amount' => 1200,
            'purpose' => 'deposit',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $otherSalon = Salon::query()->create([
            'name' => 'Other Settlement Salon',
            'slug' => 'other-settlement-salon',
            'is_active' => true,
            'is_default' => false,
            'settings' => [],
        ]);

        $this->payment([
            'salon_id' => $otherSalon->id,
            'amount' => 1900,
            'purpose' => 'deposit',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $valid = $this->payment([
            'amount' => 500,
            'purpose' => 'deposit',
        ]);

        $this->settlement()->markPaid($valid);

        $this->reservation->refresh();

        $this->assertSame(
            '500.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_cross_salon_payment_target_is_rejected(): void
    {
        $otherSalon = Salon::query()->create([
            'name' => 'Invalid Settlement Salon',
            'slug' => 'invalid-settlement-salon',
            'is_active' => true,
            'is_default' => false,
            'settings' => [],
        ]);

        $payment = $this->payment([
            'salon_id' => $otherSalon->id,
            'amount' => 500,
            'purpose' => 'deposit',
        ]);

        try {
            $this->settlement()->markPaid($payment);
            $this->fail(
                'Cross-salon settlement should be rejected.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'payment',
                $exception->errors()
            );
        }

        $payment->refresh();
        $this->reservation->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame(
            '0.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_order_settlement_does_not_touch_reservation_deposit(): void
    {
        $order = Order::query()->create([
            'id' => (string) Str::uuid(),
            'salon_id' => $this->salon->id,
            'reference' => 'CMD-'.Str::upper(
                Str::random(14)
            ),
            'total_price' => 5000,
            'status' => 'pending',
            'user_id' => $this->clientUser->id,
        ]);

        $payment = $this->payment([
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => 5000,
            'purpose' => 'full',
        ]);

        $settled = $this->settlement()->markPaid($payment);

        $this->assertSame('paid', $settled->status);

        $this->reservation->refresh();

        $this->assertSame(
            '0.00',
            $this->reservation->deposit_paid_amount
        );
    }

    private function settlement(): PaymentSettlementService
    {
        return app(PaymentSettlementService::class);
    }

    private function payment(array $overrides = []): Payment
    {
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
            'transaction_id' => 'SETTLE-'.Str::uuid(),
            'details' => [],
        ], $overrides));
    }

    private function reservation(
        Salon $salon,
        Client $client,
        float|int $total,
        float|int $deposit
    ): Reservation {
        $service = Service::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Settlement '.Str::random(10),
            'description' => 'Settlement lifecycle',
            'price' => $total,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => 'Settlement',
            'last_name' => Str::random(8),
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'position' => 'staff',
            'is_active' => true,
        ]);

        return Reservation::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => now()->addDays(10),
            'status' => 'pending',
            'notes' => 'Settlement lifecycle',
            'total_price' => $total,
            'deposit_required_amount' => $deposit,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }

    private function user(
        Salon $salon,
        string $role
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
        ]);
    }

    private function client(
        Salon $salon,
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
            'salon_id' => $salon->id,
            'user_id' => $user->id,
            'first_name' => $prefix,
            'last_name' => 'Lifecycle',
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
