<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\EmployeeUnavailability;
use App\Models\EmployeeWorkingHour;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicSlotsAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private Service $service;
    private Client $client;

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
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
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

        $this->client = Client::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => 'Cliente',
            'last_name' => 'Créneaux',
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

    public function test_slot_remains_available_when_one_qualified_employee_is_free(): void
    {
        $busyEmployee = $this->createQualifiedEmployee('BUSY');
        $freeEmployee = $this->createQualifiedEmployee('FREE');

        Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'service_id' => $this->service->id,
            'employee_id' => $busyEmployee->id,
            'scheduled_at' => '2026-08-10 10:00:00',
            'status' => 'confirmed',
            'notes' => 'Réservation existante',
            'total_price' => $this->service->price,
        ]);

        $response = $this
            ->withHeader('X-Salon-Slug', $this->salon->slug)
            ->getJson(
                '/api/public/slots?date=2026-08-10'
                .'&service_id='.$this->service->id
            );

        $response->assertOk();

        $slot = $this->slot($response->json(), '10:00');

        $this->assertSame(
            [
                'time' => '10:00',
                'unavailable' => false,
            ],
            $slot
        );

        $this->assertTrue(
            $this->service
                ->employees()
                ->whereKey($freeEmployee->id)
                ->exists()
        );
    }

    public function test_slot_is_unavailable_when_all_qualified_employees_are_blocked(): void
    {
        $busyEmployee = $this->createQualifiedEmployee('BUSY');
        $absentEmployee = $this->createQualifiedEmployee('ABSENT');

        Reservation::query()->create([
            'salon_id' => $this->salon->id,
            'client_id' => $this->client->id,
            'service_id' => $this->service->id,
            'employee_id' => $busyEmployee->id,
            'scheduled_at' => '2026-08-10 10:00:00',
            'status' => 'pending',
            'notes' => 'Réservation existante',
            'total_price' => $this->service->price,
        ]);

        EmployeeUnavailability::query()->create([
            'employee_id' => $absentEmployee->id,
            'starts_at' => '2026-08-10 09:30:00',
            'ends_at' => '2026-08-10 12:00:00',
            'type' => 'absence',
        ]);

        $response = $this
            ->withHeader('X-Salon-Slug', $this->salon->slug)
            ->getJson(
                '/api/public/slots?date=2026-08-10'
                .'&service_id='.$this->service->id
            );

        $response->assertOk();

        $this->assertSame(
            [
                'time' => '10:00',
                'unavailable' => true,
            ],
            $this->slot($response->json(), '10:00')
        );
    }

    public function test_unqualified_employee_does_not_increase_slot_capacity(): void
    {
        $this->createEmployee('UNQUALIFIED');

        $response = $this
            ->withHeader('X-Salon-Slug', $this->salon->slug)
            ->getJson(
                '/api/public/slots?date=2026-08-10'
                .'&service_id='.$this->service->id
            );

        $response->assertOk();

        $this->assertSame(
            [
                'time' => '10:00',
                'unavailable' => true,
            ],
            $this->slot($response->json(), '10:00')
        );
    }

    public function test_slot_response_keeps_existing_public_format(): void
    {
        $this->createQualifiedEmployee('FORMAT');

        $response = $this
            ->withHeader('X-Salon-Slug', $this->salon->slug)
            ->getJson(
                '/api/public/slots?date=2026-08-10'
                .'&service_id='.$this->service->id
            );

        $response->assertOk();

        $payload = $response->json();

        $this->assertCount(20, $payload);

        foreach ($payload as $slot) {
            $this->assertSame(
                ['time', 'unavailable'],
                array_keys($slot)
            );

            $this->assertIsString($slot['time']);
            $this->assertIsBool($slot['unavailable']);
        }
    }

    private function createQualifiedEmployee(string $prefix): Employee
    {
        $employee = $this->createEmployee($prefix);

        $employee->services()->attach($this->service->id);

        EmployeeWorkingHour::query()->create([
            'employee_id' => $employee->id,
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '19:00:00',
            'is_active' => true,
        ]);

        return $employee;
    }

    private function createEmployee(string $prefix): Employee
    {
        return Employee::query()->create([
            'salon_id' => $this->salon->id,
            'first_name' => $prefix,
            'last_name' => 'Créneaux',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);
    }

    private function slot(array $slots, string $time): array
    {
        return collect($slots)
            ->firstWhere('time', $time)
            ?? [];
    }
}
