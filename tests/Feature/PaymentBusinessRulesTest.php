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

class PaymentBusinessRulesTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private User $admin;
    private User $manager;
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
        $this->manager = $this->user('manager');
        $this->clientUser = $this->user('client');

        $this->client = $this->client(
            $this->clientUser,
            'Primary'
        );

        $service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Payment rules '.Str::random(8),
            'description' => 'Payment business rules',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Payment',
            'last_name' => 'Rules',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $this->reservation = Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => '2026-08-25 10:00:00',
            'status' => 'pending',
            'notes' => 'Payment business rules',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }

    public function test_manager_can_create_pending_payment(): void
    {
        Sanctum::actingAs($this->manager);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'amount' => 1000,
            ])
        )
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath(
                'reservation_id',
                $this->reservation->id
            );
    }

    public function test_status_cannot_be_injected(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'status' => 'paid',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_generic_endpoint_rejects_refund_purpose(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'purpose' => 'refund',
                'amount' => 500,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purpose');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_payment_amount_accepts_at_most_two_decimals(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'amount' => 1000.001,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_deposit_is_rejected_when_none_is_required(): void
    {
        $this->reservation->update([
            'deposit_required_amount' => 0,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'purpose' => 'deposit',
                'amount' => 500,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_deposit_cannot_exceed_required_amount(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'purpose' => 'deposit',
                'amount' => 2000.01,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_full_payment_must_equal_remaining_total(): void
    {
        $this->paidReservationPayment(
            1000,
            'deposit'
        );

        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'purpose' => 'full',
                'amount' => 3999,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_balance_cannot_exceed_remaining_total(): void
    {
        $this->paidReservationPayment(
            2000,
            'deposit'
        );

        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'purpose' => 'balance',
                'amount' => 3000.01,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_only_paid_payments_reduce_remaining_total(): void
    {
        $this->paidReservationPayment(
            1000,
            'deposit'
        );

        $this->reservationPayment([
            'amount' => 2500,
            'purpose' => 'balance',
            'status' => 'pending',
        ]);

        $this->reservationPayment([
            'amount' => 1500,
            'purpose' => 'balance',
            'status' => 'failed',
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->reservationPayload([
                'purpose' => 'full',
                'amount' => 4000,
            ])
        )
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseCount('payments', 4);
    }

    public function test_order_payment_requires_client_linked_to_owner(): void
    {
        $otherUser = $this->user('client');
        $otherClient = $this->client(
            $otherUser,
            'Other'
        );

        $order = $this->order($this->clientUser, 5000);

        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->orderPayload(
                $order,
                $otherClient,
                [
                    'amount' => 5000,
                ]
            )
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('client_id');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_order_payment_cannot_exceed_order_total(): void
    {
        $order = $this->order($this->clientUser, 5000);

        Sanctum::actingAs($this->admin);

        $this->postJson(
            '/api/payments',
            $this->orderPayload(
                $order,
                $this->client,
                [
                    'amount' => 5000.01,
                ]
            )
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 0);
    }

    private function reservationPayload(
        array $overrides = []
    ): array {
        return array_merge([
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'amount' => 1000,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
            'transaction_id' => 'RULE-'.Str::uuid(),
        ], $overrides);
    }

    private function orderPayload(
        Order $order,
        Client $client,
        array $overrides = []
    ): array {
        return array_merge([
            'client_id' => $client->id,
            'order_id' => $order->id,
            'amount' => $order->total_price,
            'purpose' => 'full',
            'payment_method' => 'Semoa',
            'transaction_id' => 'ORDER-'.Str::uuid(),
        ], $overrides);
    }

    private function paidReservationPayment(
        float|int $amount,
        string $purpose
    ): Payment {
        return $this->reservationPayment([
            'amount' => $amount,
            'purpose' => $purpose,
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    private function reservationPayment(
        array $overrides = []
    ): Payment {
        return Payment::query()->create(array_merge([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'order_id' => null,
            'amount' => 1000,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => 'EXISTING-'.Str::uuid(),
            'details' => [],
        ], $overrides));
    }

    private function order(
        User $owner,
        float|int $total
    ): Order {
        return Order::query()->create([
            'id' => (string) Str::uuid(),
            'salon_id' => $this->salon->id,
            'reference' => 'CMD-'.Str::upper(
                Str::random(14)
            ),
            'total_price' => $total,
            'status' => 'pending',
            'user_id' => $owner->id,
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
            'last_name' => 'Payment',
            'email' => $user->email,
            'phone' => 'TEST-'.Str::lower(
                Str::random(14)
            ),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }
}
