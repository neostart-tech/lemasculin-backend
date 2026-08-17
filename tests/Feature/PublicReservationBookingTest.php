<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\EmployeeWorkingHour;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicReservationBookingTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private Service $service;
    private Client $existingClient;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(
            CarbonImmutable::parse(
                '2026-08-03 08:00:00',
                'Africa/Lome'
            )
        );

        $this->salon = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'is_active' => true,
            'is_default' => false,
            'settings' => ['timezone' => 'Africa/Lome'],
        ]);

        $this->service = Service::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Massage détente',
            'description' => 'Service de test',
            'price' => 5000,
            'duration_minutes' => 60,
            'is_active' => true,
        ]);

        $category = ClientCategory::query()->firstOrCreate(
            [
                'salon_id' => $this->salon->id,
                'name' => 'Standard',
            ],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $this->existingClient = Client::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Cliente',
            'last_name' => 'Existante',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_dispo_assigns_the_free_qualified_employee(): void
    {
        $busyEmployee = $this->createQualifiedEmployee('BUSY');
        $freeEmployee = $this->createQualifiedEmployee('FREE');

        $this->createExistingReservation($busyEmployee);

        $response = $this->postBooking(['expert' => 'dispo']);

        $response
            ->assertCreated()
            ->assertJsonPath(
                'message',
                'Réservation confirmée avec succès.'
            )
            ->assertJsonPath(
                'reservation.employee_id',
                $freeEmployee->id
            )
            ->assertJsonMissingPath('reservation.salon_id');
    }

    public function test_explicit_busy_employee_is_rejected(): void
    {
        $busyEmployee = $this->createQualifiedEmployee('BUSY');
        $this->createQualifiedEmployee('FREE');
        $this->createExistingReservation($busyEmployee);

        $this->postBooking([
            'expert' => (string) $busyEmployee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('time');

        $this->assertDatabaseCount('reservations', 1);
    }

    public function test_second_booking_of_single_employee_is_rejected(): void
    {
        $this->createQualifiedEmployee('ONLY');

        $this->postBooking(['tel' => 'TEST-FIRST'])
            ->assertCreated();

        $this->postBooking(['tel' => 'TEST-SECOND'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('time');

        $this->assertDatabaseCount('reservations', 1);
    }

    public function test_employee_from_another_salon_is_rejected(): void
    {
        $otherSalon = Salon::query()->create([
            'name' => 'Other Salon',
            'slug' => 'other-salon',
            'is_active' => true,
            'is_default' => false,
            'settings' => ['timezone' => 'Africa/Lome'],
        ]);

        $otherService = Service::query()->create([
            'salon_id' => $otherSalon->id,
            'name' => 'Other Service',
            'description' => 'Other',
            'price' => 5000,
            'duration_minutes' => 60,
            'is_active' => true,
        ]);

        $otherEmployee = $this->createQualifiedEmployee(
            'OTHER',
            $otherSalon,
            $otherService
        );

        $this->postBooking([
            'expert' => (string) $otherEmployee->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('time');

        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_past_booking_does_not_create_client(): void
    {
        $this->createQualifiedEmployee('PAST');
        $clientsBefore = Client::query()->count();

        $this->postBooking([
            'date' => '2026-08-03',
            'time' => '07:30',
            'tel' => 'TEST-PAST',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('time');

        $this->assertDatabaseCount('reservations', 0);
        $this->assertSame($clientsBefore, Client::query()->count());
    }

    private function postBooking(array $overrides = [])
    {
        return $this
            ->withHeader('X-Salon-Slug', $this->salon->slug)
            ->postJson(
                '/api/public/reservations',
                array_merge([
                    'service_id' => $this->service->id,
                    'date' => '2026-08-10',
                    'time' => '10:00',
                    'nom' => 'Cliente Test',
                    'tel' => 'TEST-'.Str::lower(Str::random(14)),
                    'expert' => 'dispo',
                ], $overrides)
            );
    }

    private function createExistingReservation(
        Employee $employee
    ): Reservation {
        return Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->existingClient->id,
            'service_id' => $this->service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => '2026-08-10 10:00:00',
            'status' => 'confirmed',
            'notes' => 'Réservation existante',
            'total_price' => $this->service->price,
        ]);
    }

    private function createQualifiedEmployee(
        string $prefix,
        ?Salon $salon = null,
        ?Service $service = null
    ): Employee {
        $salon ??= $this->salon;
        $service ??= $this->service;

        $employee = Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Réservation',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);

        $employee->services()->attach($service->id);

        EmployeeWorkingHour::query()->create([
            'employee_id' => $employee->id,
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '19:00:00',
            'is_active' => true,
        ]);

        return $employee;
    }
}
