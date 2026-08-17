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
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentMethodProviderRulesTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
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

        $this->manager = $this->user('manager');
        $this->clientUser = $this->user('client');

        $this->client = $this->client(
            $this->clientUser,
            'Provider'
        );

        $service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Provider rules '.Str::random(8),
            'description' => 'Payment provider rules',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Provider',
            'last_name' => 'Rules',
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
            'scheduled_at' => '2026-08-25 15:00:00',
            'status' => 'pending',
            'notes' => 'Provider rules',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }

    public function test_cash_payment_accepts_no_provider_and_persists_null(): void
    {
        Sanctum::actingAs($this->manager);

        $response = $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'cash',
            ])
        );

        $response
            ->assertCreated()
            ->assertJsonPath('payment_method', 'cash')
            ->assertJsonPath('payment_provider', null);

        $this->assertDatabaseHas('payments', [
            'salon_id' => $this->salon->id,
            'reservation_id' => $this->reservation->id,
            'payment_method' => 'cash',
            'payment_provider' => null,
            'status' => 'pending',
        ]);
    }

    public function test_cash_payment_rejects_external_provider(): void
    {
        Sanctum::actingAs($this->manager);

        $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'cash',
                'payment_provider' => 'cashpay',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'payment_provider'
            );

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_tmoney_requires_provider(): void
    {
        Sanctum::actingAs($this->manager);

        $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'tmoney',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'payment_provider'
            );

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_flooz_requires_provider(): void
    {
        Sanctum::actingAs($this->manager);

        $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'flooz',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'payment_provider'
            );

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_tmoney_with_cashpay_is_accepted_and_persisted(): void
    {
        Sanctum::actingAs($this->manager);

        $response = $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'tmoney',
                'payment_provider' => 'cashpay',
            ])
        );

        $response
            ->assertCreated()
            ->assertJsonPath(
                'payment_method',
                'tmoney'
            )
            ->assertJsonPath(
                'payment_provider',
                'cashpay'
            );

        $this->assertDatabaseHas('payments', [
            'salon_id' => $this->salon->id,
            'reservation_id' => $this->reservation->id,
            'payment_method' => 'tmoney',
            'payment_provider' => 'cashpay',
            'status' => 'pending',
        ]);
    }

    public function test_flooz_with_paygate_is_accepted_and_persisted(): void
    {
        Sanctum::actingAs($this->manager);

        $response = $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'flooz',
                'payment_provider' => 'paygate',
            ])
        );

        $response
            ->assertCreated()
            ->assertJsonPath(
                'payment_method',
                'flooz'
            )
            ->assertJsonPath(
                'payment_provider',
                'paygate'
            );

        $this->assertDatabaseHas('payments', [
            'salon_id' => $this->salon->id,
            'reservation_id' => $this->reservation->id,
            'payment_method' => 'flooz',
            'payment_provider' => 'paygate',
            'status' => 'pending',
        ]);
    }

    public function test_legacy_semoa_is_rejected_for_new_payment(): void
    {
        Sanctum::actingAs($this->manager);

        $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'Semoa',
                'payment_provider' => 'cashpay',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'payment_method'
            );

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_generic_mobile_money_is_rejected_for_new_payment(): void
    {
        Sanctum::actingAs($this->manager);

        $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'mobile_money',
                'payment_provider' => 'cashpay',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'payment_method'
            );

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_unknown_provider_is_rejected(): void
    {
        Sanctum::actingAs($this->manager);

        $this->postJson(
            '/api/payments',
            $this->payload([
                'payment_method' => 'tmoney',
                'payment_provider' => 'unknown-gateway',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'payment_provider'
            );

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_service_rejects_mobile_method_without_provider(): void
    {
        try {
            app(PaymentService::class)
                ->processPayment(
                    $this->salon,
                    $this->payload([
                        'payment_method' => 'tmoney',
                    ])
                );

            $this->fail(
                'PaymentService should reject missing provider.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'payment_provider',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_service_rejects_provider_for_cash(): void
    {
        try {
            app(PaymentService::class)
                ->processPayment(
                    $this->salon,
                    $this->payload([
                        'payment_method' => 'cash',
                        'payment_provider' => 'paygate',
                    ])
                );

            $this->fail(
                'PaymentService should reject provider for cash.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'payment_provider',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount(
            'payments',
            0
        );
    }

    public function test_service_persists_valid_method_provider_pair(): void
    {
        $payment = app(PaymentService::class)
            ->processPayment(
                $this->salon,
                $this->payload([
                    'payment_method' => 'tmoney',
                    'payment_provider' => 'paygate',
                ])
            );

        $this->assertSame(
            'tmoney',
            $payment->payment_method
        );

        $this->assertSame(
            'paygate',
            $payment->payment_provider
        );

        $this->assertSame(
            'pending',
            $payment->status
        );
    }

    private function payload(
        array $overrides = []
    ): array {
        return array_merge([
            'client_id' => $this->client->id,
            'reservation_id' => $this->reservation->id,
            'amount' => 1000,
            'purpose' => 'deposit',
            'payment_method' => 'cash',
        ], $overrides);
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
                'description' => 'Clients reguliers',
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
