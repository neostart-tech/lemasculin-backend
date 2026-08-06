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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentBusinessEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private User $admin;
    private User $clientUser;
    private Client $client;
    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->admin = $this->user('admin');
        $this->clientUser = $this->user('client');
        $this->client = $this->client(
            $this->salon,
            $this->clientUser,
            'Primary'
        );

        $service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Payment edge '.Str::random(8),
            'description' => 'Payment edge cases',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Payment',
            'last_name' => 'Edge',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $this->reservation = Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => '2026-08-26 10:00:00',
            'status' => 'pending',
            'notes' => 'Payment edge cases',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);

        Sanctum::actingAs($this->admin);
    }

    public function test_exact_remaining_deposit_is_accepted(): void
    {
        $this->paidReservationPayment(1500, 'deposit');

        $this->postJson('/api/payments', $this->reservationPayload([
            'purpose' => 'deposit',
            'amount' => 500,
        ]))
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_deposit_is_rejected_after_required_amount_is_paid(): void
    {
        $this->paidReservationPayment(2000, 'deposit');

        $this->postJson('/api/payments', $this->reservationPayload([
            'purpose' => 'deposit',
            'amount' => 1,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_balance_requires_deposit_to_be_fully_paid(): void
    {
        $this->paidReservationPayment(1000, 'deposit');

        $this->postJson('/api/payments', $this->reservationPayload([
            'purpose' => 'balance',
            'amount' => 4000,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purpose');

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_balance_must_equal_exact_remaining_total(): void
    {
        $this->paidReservationPayment(2000, 'deposit');

        $this->postJson('/api/payments', $this->reservationPayload([
            'purpose' => 'balance',
            'amount' => 2500,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_exact_balance_is_accepted_after_deposit(): void
    {
        $this->paidReservationPayment(2000, 'deposit');

        $this->postJson('/api/payments', $this->reservationPayload([
            'purpose' => 'balance',
            'amount' => 3000,
        ]))
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_new_payment_is_rejected_when_reservation_is_fully_paid(): void
    {
        $this->paidReservationPayment(5000, 'full');

        $this->postJson('/api/payments', $this->reservationPayload([
            'purpose' => 'full',
            'amount' => 1,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_other_salon_payment_does_not_reduce_current_balance(): void
    {
        $otherSalon = Salon::query()->create([
            'name' => 'Other Salon',
            'slug' => 'other-payment-edge',
            'is_active' => true,
            'is_default' => false,
            'settings' => [],
        ]);

        Payment::query()->create([
            'salon_id' => $otherSalon->id,
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'order_id' => null,
            'amount' => 5000,
            'purpose' => 'full',
            'payment_method' => 'cash',
            'status' => 'paid',
            'paid_at' => now(),
            'transaction_id' => 'OTHER-'.Str::uuid(),
            'details' => [],
        ]);

        $this->postJson('/api/payments', $this->reservationPayload([
            'purpose' => 'full',
            'amount' => 5000,
        ]))
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_order_full_payment_uses_exact_remaining_amount(): void
    {
        $order = $this->order(5000);
        $this->paidOrderPayment($order, 2000);

        $this->postJson('/api/payments', $this->orderPayload($order, [
            'purpose' => 'full',
            'amount' => 3000,
        ]))
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_new_order_payment_is_rejected_when_order_is_fully_paid(): void
    {
        $order = $this->order(5000);
        $this->paidOrderPayment($order, 5000);

        $this->postJson('/api/payments', $this->orderPayload($order, [
            'purpose' => 'full',
            'amount' => 1,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 1);
    }

    private function reservationPayload(array $overrides = []): array
    {
        return array_merge([
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'amount' => 1000,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
            'transaction_id' => 'EDGE-'.Str::uuid(),
        ], $overrides);
    }

    private function orderPayload(
        Order $order,
        array $overrides = []
    ): array {
        return array_merge([
            'client_id' => $this->client->id,
            'order_id' => $order->id,
            'amount' => $order->total_price,
            'purpose' => 'full',
            'payment_method' => 'Semoa',
            'transaction_id' => 'ORDER-EDGE-'.Str::uuid(),
        ], $overrides);
    }

    private function paidReservationPayment(
        float|int $amount,
        string $purpose
    ): Payment {
        return Payment::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'order_id' => null,
            'amount' => $amount,
            'purpose' => $purpose,
            'payment_method' => 'cash',
            'status' => 'paid',
            'paid_at' => now(),
            'transaction_id' => 'PAID-'.Str::uuid(),
            'details' => [],
        ]);
    }

    private function paidOrderPayment(
        Order $order,
        float|int $amount
    ): Payment {
        return Payment::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => null,
            'order_id' => $order->id,
            'amount' => $amount,
            'purpose' => 'full',
            'payment_method' => 'cash',
            'status' => 'paid',
            'paid_at' => now(),
            'transaction_id' => 'ORDER-PAID-'.Str::uuid(),
            'details' => [],
        ]);
    }

    private function order(float|int $total): Order
    {
        return Order::query()->create([
            'id' => (string) Str::uuid(),
            'salon_id' => $this->salon->id,
            'reference' => 'CMD-'.Str::upper(Str::random(14)),
            'total_price' => $total,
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
            'last_name' => 'Payment',
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
