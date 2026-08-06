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
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentCallbackCoreTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'callback-test-secret-32-bytes-minimum-key';

    private Salon $salon;
    private Client $client;
    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cashpay.apikey' => self::SECRET,
        ]);

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Callback Client',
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

        $this->client = Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $user->id,
            'first_name' => 'Callback',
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
            'name' => 'Callback '.Str::random(10),
            'description' => 'Callback core tests',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Callback',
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
            'notes' => 'Callback core tests',
            'total_price' => 5000,
            'deposit_required_amount' => 2000,
            'deposit_paid_amount' => 0,
            'reschedule_count' => 0,
        ]);
    }

    public function test_callback_requires_token(): void
    {
        $this->postJson('/api/paiements/callback')
            ->assertStatus(400)
            ->assertExactJson([
                'error' => 'Token manquant',
            ]);
    }

    public function test_callback_rejects_invalid_jwt(): void
    {
        $this->postJson('/api/paiements/callback', [
            'token' => 'not-a-jwt',
        ])
            ->assertStatus(400)
            ->assertExactJson([
                'error' => 'JWT invalide',
            ]);
    }

    public function test_callback_validates_required_claims(): void
    {
        $token = $this->token([]);

        $this->postJson('/api/paiements/callback', [
            'token' => $token,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'order_reference',
                'amount',
                'state',
            ]);
    }

    public function test_callback_returns_not_found_for_unknown_payment(): void
    {
        $token = $this->token([
            'order_reference' => 'UNKNOWN-'.Str::uuid(),
            'amount' => 1000,
            'state' => 'Paid',
        ]);

        $this->postJson('/api/paiements/callback', [
            'token' => $token,
        ])
            ->assertNotFound()
            ->assertExactJson([
                'error' => 'Paiement inconnu',
            ]);
    }

    public function test_callback_compares_decimal_amounts_exactly(): void
    {
        $payment = $this->payment([
            'amount' => 1000.50,
        ]);

        $token = $this->token([
            'order_reference' => $payment->transaction_id,
            'amount' => 1000.99,
            'state' => 'Paid',
        ]);

        $this->postJson('/api/paiements/callback', [
            'token' => $token,
        ])
            ->assertStatus(403)
            ->assertExactJson([
                'error' => 'Montant incohérent',
            ]);

        $payment->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->paid_at);
    }

    public function test_paid_callback_synchronizes_reservation_deposit(): void
    {
        $payment = $this->payment([
            'amount' => 1000,
            'purpose' => 'deposit',
        ]);

        $response = $this->postJson(
            '/api/paiements/callback',
            [
                'token' => $this->token([
                    'order_reference' => (
                        $payment->transaction_id
                    ),
                    'amount' => 1000,
                    'state' => 'Paid',
                ]),
            ]
        );

        $response
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $payment->refresh();
        $this->reservation->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(
            '1000.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_failed_callback_recalculates_paid_deposit(): void
    {
        $payment = $this->payment([
            'amount' => 1000,
            'purpose' => 'deposit',
            'status' => 'paid',
            'paid_at' => now()->subMinute(),
        ]);

        $this->reservation->update([
            'deposit_paid_amount' => 1000,
        ]);

        $this->postJson('/api/paiements/callback', [
            'token' => $this->token([
                'order_reference' => $payment->transaction_id,
                'amount' => 1000,
                'state' => 'Failed',
            ]),
        ])
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $payment->refresh();
        $this->reservation->refresh();

        $this->assertSame('failed', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame(
            '0.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_paid_callback_replay_is_idempotent(): void
    {
        $paidAt = now()->subMinutes(5);

        $payment = $this->payment([
            'amount' => 1000,
            'purpose' => 'deposit',
            'status' => 'paid',
            'paid_at' => $paidAt,
        ]);

        $this->reservation->update([
            'deposit_paid_amount' => 1000,
        ]);

        $this->postJson('/api/paiements/callback', [
            'token' => $this->token([
                'order_reference' => $payment->transaction_id,
                'amount' => 1000,
                'state' => 'Paid',
            ]),
        ])
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $payment->refresh();
        $this->reservation->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame(
            $paidAt->format('Y-m-d H:i:s'),
            $payment->paid_at?->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            '1000.00',
            $this->reservation->deposit_paid_amount
        );
    }

    public function test_callback_does_not_log_token_or_raw_body(): void
    {
        Log::spy();

        $token = $this->token([
            'order_reference' => 'UNKNOWN-'.Str::uuid(),
            'amount' => 1000,
            'state' => 'Paid',
        ]);

        $this->postJson('/api/paiements/callback', [
            'token' => $token,
        ])->assertNotFound();

        Log::shouldNotHaveReceived('info');
    }

    private function payment(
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
            'transaction_id' => 'CALLBACK-'.Str::uuid(),
            'details' => [],
        ], $overrides));
    }

    private function token(array $payload): string
    {
        return JWT::encode(
            $payload,
            self::SECRET,
            'HS256'
        );
    }
}
