<?php

namespace Tests\Feature;

use App\Http\Controllers\Paiements\PaiementController;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationReschedule;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReservationFinancialStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_storage_and_relations_are_available(): void
    {
        [$salon, $user, $reservation] = $this->fixture();

        $firstPayment = Payment::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $reservation->client_id,
            'reservation_id' => $reservation->id,
            'amount' => 1000,
            'purpose' => 'deposit',
            'payment_method' => 'cash',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        Payment::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $reservation->client_id,
            'reservation_id' => $reservation->id,
            'amount' => 4000,
            'purpose' => 'balance',
            'payment_method' => 'cash',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $reschedule = ReservationReschedule::query()->create([
            'salon_id' => $salon->id,
            'reservation_id' => $reservation->id,
            'old_employee_id' => $reservation->employee_id,
            'new_employee_id' => $reservation->employee_id,
            'rescheduled_by_user_id' => $user->id,
            'old_scheduled_at' => '2026-08-10 10:00:00',
            'new_scheduled_at' => '2026-08-11 10:00:00',
            'source' => 'admin',
            'was_free' => true,
        ]);

        $this->assertSame(2, $reservation->payments()->count());
        $this->assertSame(
            $firstPayment->id,
            $reservation->payment()->first()->id
        );
        $this->assertSame(
            $reschedule->id,
            $reservation->reschedules()->first()->id
        );
        $this->assertArrayNotHasKey(
            'salon_id',
            $reschedule->toArray()
        );

        $reservationColumns = collect(
            Schema::getColumns('reservations')
        )->keyBy('name');

        $paymentColumns = collect(
            Schema::getColumns('payments')
        )->keyBy('name');

        $this->assertFalse(
            $reservationColumns['salon_id']['nullable']
        );
        $this->assertFalse(
            $paymentColumns['salon_id']['nullable']
        );
    }

    public function test_payment_service_scopes_all_references_to_salon(): void
    {
        [$salon, $user, $reservation] = $this->fixture();

        $otherSalon = Salon::query()->create([
            'name' => 'Other',
            'slug' => 'other',
            'is_active' => true,
            'is_default' => false,
            'settings' => [],
        ]);

        [, , $otherReservation] = $this->fixture(
            $otherSalon,
            'OTHER'
        );

        $service = app(PaymentService::class);

        $payment = $service->processPayment(
            $salon,
            [
                'client_id' => $reservation->client_id,
                'reservation_id' => $reservation->id,
                'amount' => 1000,
                'purpose' => 'deposit',
                'payment_method' => 'cash',
            ]
        );

        $this->assertSame($salon->id, $payment->salon_id);

        $this->expectException(
            \Illuminate\Database\Eloquent\ModelNotFoundException::class
        );

        $service->processPayment(
            $salon,
            [
                'client_id' => $otherReservation->client_id,
                'reservation_id' => $otherReservation->id,
                'amount' => 1000,
                'purpose' => 'deposit',
                'payment_method' => 'cash',
            ]
        );
    }

    public function test_paiement_controller_matches_supported_routes(): void
    {
        $this->assertTrue(
            class_exists(PaiementController::class)
        );

        $this->assertFileExists(
            app_path(
                'Http/Controllers/Paiements/'
                .'PaiementController.php'
            )
        );

        $reflection = new \ReflectionClass(
            PaiementController::class
        );

        foreach (
            ['callback', 'index', 'store', 'show']
            as $method
        ) {
            $this->assertTrue(
                $reflection->hasMethod($method),
                "Missing payment method: {$method}"
            );
        }

        $this->assertFalse(
            $reflection->hasMethod('update')
        );

        $this->assertFalse(
            $reflection->hasMethod('destroy')
        );

        $routes = file_get_contents(
            base_path('routes/api.php')
        );

        /*
         * The payment resource declaration may be formatted across several
         * lines. Assert the supported actions rather than source whitespace.
         */
        $this->assertStringContainsString(
            "'payments',",
            $routes
        );

        $this->assertStringContainsString(
            "'App\\Http\\Controllers\\Paiements\\PaiementController'",
            $routes
        );

        $this->assertMatchesRegularExpression(
            "/->only\\(\\s*\\[\\s*'index'\\s*,\\s*'store'\\s*,\\s*'show'\\s*\\]\\s*\\);/",
            $routes
        );
    }

    public function test_payment_api_is_scoped_to_authenticated_salon(): void
    {
        [$salon, $user, $reservation] = $this->fixture();

        \Laravel\Sanctum\Sanctum::actingAs($user);

        $response = $this->postJson(
            '/api/payments',
            [
                'client_id' => $reservation->client_id,
                'reservation_id' => $reservation->id,
                'amount' => 1000,
                'purpose' => 'deposit',
                'payment_method' => 'cash',
            ]
        );

        $response
            ->assertCreated()
            ->assertJsonPath(
                'reservation_id',
                $reservation->id
            )
            ->assertJsonPath(
                'purpose',
                'deposit'
            )
            ->assertJsonMissingPath('salon_id');

        $this->assertDatabaseHas('payments', [
            'salon_id' => $salon->id,
            'reservation_id' => $reservation->id,
            'purpose' => 'deposit',
            'status' => 'pending',
            'paid_at' => null,
        ]);
    }

    private function fixture(
        ?Salon $salon = null,
        string $prefix = 'FOUNDATION'
    ): array {
        $salon ??= Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => $prefix.' User',
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => 'admin',
        ]);

        $client = Client::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Financial',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $service = Service::query()->create([
            'salon_id' => $salon->id,
            'name' => $prefix.' '.Str::random(8),
            'description' => 'Financial storage service',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);

        $employee = Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Financial',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $reservation = Reservation::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => '2026-08-10 10:00:00',
            'status' => 'pending',
            'notes' => 'Financial storage',
            'total_price' => $service->price,
            'deposit_required_amount' => 1000,
            'deposit_paid_amount' => 0,
        ]);

        return [$salon, $user, $reservation];
    }
}
