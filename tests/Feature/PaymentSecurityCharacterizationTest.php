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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentSecurityCharacterizationTest extends TestCase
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
            'user_id' => $this->clientUser->id,
            'first_name' => 'Payment',
            'last_name' => 'Client',
            'email' => $this->clientUser->email,
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Payment '.Str::random(8),
            'description' => 'Payment security service',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Payment',
            'last_name' => 'Employee',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $this->reservation = Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => '2026-08-20 10:00:00',
            'status' => 'pending',
            'notes' => 'Payment characterization',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }

    public function test_payment_routes_reject_client_role(): void
    {
        Sanctum::actingAs($this->clientUser);

        $this->getJson('/api/payments')
            ->assertForbidden();

        $this->postJson(
            '/api/payments',
            $this->paymentPayload()
        )->assertForbidden();

        $payment = $this->payment([
            'transaction_id' => 'ROLE-'.Str::uuid(),
        ]);

        $this->getJson("/api/payments/{$payment->id}")
            ->assertForbidden();
    }

    public function test_payment_without_explicit_status_starts_pending(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson(
            '/api/payments',
            $this->paymentPayload([
                'transaction_id' => 'PENDING-'.Str::uuid(),
            ])
        );

        $response
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseHas('payments', [
            'id' => $response->json('id'),
            'status' => 'pending',
            'paid_at' => null,
        ]);
    }

    public function test_payment_requires_exactly_one_business_target(): void
    {
        Sanctum::actingAs($this->admin);

        $withoutTarget = $this->paymentPayload([
            'reservation_id' => null,
            'transaction_id' => 'NO-TARGET-'.Str::uuid(),
        ]);

        $this->postJson('/api/payments', $withoutTarget)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reservation_id');

        $order = Order::query()->create([
            'id' => (string) Str::uuid(),
            'salon_id' => $this->salon->id,
            'reference' => 'ORDER-'.Str::upper(Str::random(12)),
            'total_price' => 5000,
            'status' => 'pending',
            'user_id' => $this->clientUser->id,
        ]);

        $withBothTargets = $this->paymentPayload([
            'order_id' => $order->id,
            'transaction_id' => 'BOTH-'.Str::uuid(),
        ]);

        $this->postJson('/api/payments', $withBothTargets)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_id');
    }

    public function test_payment_resource_preserves_legacy_keys_with_current_values(): void
    {
        $payment = $this->payment([
            'amount' => 1750.50,
            'payment_method' => 'mobile_money',
            'status' => 'pending',
            'transaction_id' => 'RESOURCE-'.Str::uuid(),
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson("/api/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('id', $payment->id)
            ->assertJsonPath(
                'reservation_id',
                $this->reservation->id
            )
            ->assertJsonPath(
                'moyen_paiement',
                'mobile_money'
            )
            ->assertJsonPath(
                'reference_transaction',
                $payment->transaction_id
            )
            ->assertJsonPath('montant', '1750.50')
            ->assertJsonPath('statut', 'pending')
            ->assertJsonMissingPath('salon_id');
    }

    public function test_transaction_reference_is_unique_when_present(): void
    {
        $reference = 'UNIQUE-'.Str::uuid();

        $this->payment([
            'transaction_id' => $reference,
        ]);

        $this->expectException(QueryException::class);

        $this->payment([
            'transaction_id' => $reference,
        ]);
    }

    public function test_payment_database_default_status_is_pending(): void
    {
        $statusColumn = collect(
            Schema::getColumns('payments')
        )->firstWhere('name', 'status');

        $this->assertNotNull($statusColumn);

        $this->assertSame(
            'pending',
            trim(
                (string) ($statusColumn['default'] ?? ''),
                "'\""
            )
        );
    }

    public function test_order_salon_id_is_required(): void
    {
        $salonColumn = collect(
            Schema::getColumns('orders')
        )->firstWhere('name', 'salon_id');

        $this->assertNotNull($salonColumn);
        $this->assertFalse(
            (bool) ($salonColumn['nullable'] ?? true)
        );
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

    private function paymentPayload(array $overrides = []): array
    {
        return array_merge([
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'amount' => 2000,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
        ], $overrides);
    }

    private function payment(array $overrides = []): Payment
    {
        return Payment::query()->create(array_merge([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'order_id' => null,
            'amount' => 2000,
            'purpose' => 'deposit',
            'payment_method' => 'Semoa',
            'status' => 'pending',
            'paid_at' => null,
            'transaction_id' => null,
            'details' => [],
        ], $overrides));
    }
}
