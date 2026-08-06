<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use App\Services\EmployeeAvailabilityService;
use App\Services\ReservationDepositService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReservationDepositConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private Salon $otherSalon;
    private User $admin;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->salon->update([
            'settings' => [
                'timezone' => 'Africa/Lome',
                'currency' => 'XOF',
                'reservation_enabled' => true,
            ],
        ]);

        $this->otherSalon = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
                'currency' => 'XOF',
                'reservation_enabled' => true,
            ],
        ]);

        $this->admin = $this->user(
            $this->salon,
            'admin'
        );

        $this->staff = $this->user(
            $this->salon,
            'staff'
        );
    }

    public function test_public_configuration_is_disabled_by_default(): void
    {
        $response = $this->getJson(
            '/api/public/reservation-settings'
        );

        $response
            ->assertOk()
            ->assertExactJson([
                'deposit_enabled' => false,
                'deposit_amount' => 0,
                'currency' => 'XOF',
            ]);
    }

    public function test_admin_updates_only_current_salon_configuration(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->putJson(
            '/api/salon/reservation-settings',
            [
                'deposit_enabled' => true,
                'deposit_amount' => 2500,
            ]
        );

        $response
            ->assertOk()
            ->assertExactJson([
                'deposit_enabled' => true,
                'deposit_amount' => 2500,
                'currency' => 'XOF',
            ]);

        $this->salon->refresh();
        $this->otherSalon->refresh();

        $this->assertTrue(
            (bool) data_get(
                $this->salon->settings,
                'deposit_enabled'
            )
        );

        $this->assertSame(
            2500,
            (int) data_get(
                $this->salon->settings,
                'deposit_amount'
            )
        );

        $this->assertSame(
            'Africa/Lome',
            data_get($this->salon->settings, 'timezone')
        );

        $this->assertNull(
            data_get(
                $this->otherSalon->settings,
                'deposit_enabled'
            )
        );
    }

    public function test_enabled_deposit_requires_positive_amount(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson(
            '/api/salon/reservation-settings',
            [
                'deposit_enabled' => true,
                'deposit_amount' => 0,
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('deposit_amount');
    }

    public function test_staff_cannot_manage_deposit_configuration(): void
    {
        Sanctum::actingAs($this->staff);

        $this->putJson(
            '/api/salon/reservation-settings',
            [
                'deposit_enabled' => true,
                'deposit_amount' => 1000,
            ]
        )->assertForbidden();
    }

    public function test_required_amount_is_capped_by_service_price(): void
    {
        $this->salon->update([
            'settings' => array_merge(
                $this->salon->settings ?? [],
                [
                    'deposit_enabled' => true,
                    'deposit_amount' => 8000,
                ]
            ),
        ]);

        $service = $this->service(
            $this->salon,
            5000
        );

        $required = app(
            ReservationDepositService::class
        )->requiredAmount(
            $this->salon->fresh(),
            $service
        );

        $this->assertSame('5000.00', $required);
    }

    public function test_admin_booking_freezes_current_deposit_amount(): void
    {
        $this->salon->update([
            'settings' => array_merge(
                $this->salon->settings ?? [],
                [
                    'deposit_enabled' => true,
                    'deposit_amount' => 2000,
                ]
            ),
        ]);

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $client = Client::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Deposit',
            'last_name' => 'Client',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $service = $this->service(
            $this->salon,
            5000
        );

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Deposit',
            'last_name' => 'Employee',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin);

        $response = $this->postJson(
            '/api/reservations',
            [
                'client_id' => $client->id,
                'service_id' => $service->id,
                'employee_id' => $employee->id,
                'scheduled_at' => '2026-08-20 10:00:00',
                'notes' => 'Deposit configuration test',
            ]
        );

        $response
            ->assertCreated()
            ->assertJsonPath(
                'deposit_required_amount',
                '2000.00'
            )
            ->assertJsonPath(
                'deposit_paid_amount',
                '0.00'
            )
            ->assertJsonMissingPath('salon_id');

        $reservation = Reservation::query()->findOrFail(
            $response->json('id')
        );

        $this->salon->update([
            'settings' => array_merge(
                $this->salon->settings ?? [],
                ['deposit_amount' => 3000]
            ),
        ]);

        $this->assertSame(
            '2000.00',
            $reservation->fresh()->deposit_required_amount
        );
    }

    public function test_public_booking_freezes_current_deposit_amount(): void
    {
        $this->salon->update([
            'settings' => array_merge(
                $this->salon->settings ?? [],
                [
                    'deposit_enabled' => true,
                    'deposit_amount' => 1500,
                ]
            ),
        ]);

        $service = $this->service(
            $this->salon,
            5000
        );

        $employee = Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Public',
            'last_name' => 'Deposit',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $this->mock(
            EmployeeAvailabilityService::class,
            function ($mock) use ($employee): void {
                $mock
                    ->shouldReceive('lockAvailableEmployee')
                    ->once()
                    ->andReturn($employee);
            }
        );

        $startsAt = CarbonImmutable::now('Africa/Lome')
            ->addDays(10)
            ->setTime(10, 0);

        $response = $this->postJson(
            '/api/public/reservations',
            [
                'service_id' => $service->id,
                'date' => $startsAt->format('Y-m-d'),
                'time' => $startsAt->format('H:i'),
                'nom' => 'Public Deposit Client',
                'tel' => 'TEST-'.Str::lower(Str::random(14)),
                'expert' => 'dispo',
            ]
        );

        $response
            ->assertCreated()
            ->assertJsonPath(
                'reservation.deposit_required_amount',
                '1500.00'
            )
            ->assertJsonPath(
                'reservation.deposit_paid_amount',
                '0.00'
            )
            ->assertJsonMissingPath(
                'reservation.salon_id'
            );

        $reservation = Reservation::query()->findOrFail(
            $response->json('reservation.id')
        );

        $this->salon->update([
            'settings' => array_merge(
                $this->salon->settings ?? [],
                ['deposit_amount' => 3000]
            ),
        ]);

        $this->assertSame(
            '1500.00',
            $reservation->fresh()->deposit_required_amount
        );
    }

    public function test_staff_cannot_access_admin_reservations(): void
    {
        Sanctum::actingAs($this->staff);

        $this->getJson('/api/reservations')
            ->assertForbidden();

        $this->postJson(
            '/api/reservations',
            []
        )->assertForbidden();
    }

    public function test_booking_integrations_and_routes_are_present(): void
    {
        $publicBooking = file_get_contents(
            app_path(
                'Services/PublicReservationBookingService.php'
            )
        );

        $adminController = file_get_contents(
            app_path(
                'Http/Controllers/ReservationController.php'
            )
        );

        $routes = file_get_contents(
            base_path('routes/api.php')
        );

        foreach (
            [$publicBooking, $adminController]
            as $source
        ) {
            $this->assertStringContainsString(
                'ReservationDepositService',
                $source
            );

            $this->assertStringContainsString(
                "'deposit_required_amount'",
                $source
            );

            $this->assertStringContainsString(
                "'deposit_paid_amount'",
                $source
            );
        }

        $this->assertStringContainsString(
            "'/public/reservation-settings'",
            $routes
        );

        $this->assertStringContainsString(
            "'/salon/reservation-settings'",
            $routes
        );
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

    private function service(
        Salon $salon,
        int $price
    ): Service {
        return Service::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Deposit '.Str::random(8),
            'description' => 'Deposit configuration service',
            'price' => $price,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);
    }
}
