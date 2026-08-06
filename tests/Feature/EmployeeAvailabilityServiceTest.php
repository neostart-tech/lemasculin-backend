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
use App\Services\EmployeeAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class EmployeeAvailabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;
    private Salon $sabEsthetic;
    private Client $client;
    private EmployeeAvailabilityService $availability;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->leMasculin->update([
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);

        $this->sabEsthetic = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);

        $category = ClientCategory::query()->firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        $this->client = Client::query()->create([
            'salon_id' => $this->leMasculin->id,
            'first_name' => 'Availability',
            'last_name' => 'Client',
            'email' => Str::uuid().'@example.test',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $this->availability = app(
            EmployeeAvailabilityService::class
        );
    }

    public function test_capacity_counts_only_qualified_active_employees(): void
    {
        $service = $this->createService(
            $this->leMasculin,
            'Massage',
            60
        );

        $first = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'FIRST'
        );

        $second = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'SECOND'
        );

        $unqualified = $this->createEmployee(
            $this->leMasculin,
            'UNQUALIFIED'
        );

        $inactive = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'INACTIVE',
            false
        );

        $otherSalon = $this->createQualifiedEmployee(
            $this->sabEsthetic,
            $this->createService(
                $this->sabEsthetic,
                'Other',
                60
            ),
            'OTHER'
        );

        $available = $this->availability->availableEmployees(
            $this->leMasculin,
            $service,
            '2026-08-10 10:00:00'
        );

        $this->assertSame(2, $available->count());
        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            $available->modelKeys()
        );

        $this->assertFalse($available->contains($unqualified));
        $this->assertFalse($available->contains($inactive));
        $this->assertFalse($available->contains($otherSalon));

        $this->assertSame(
            2,
            $this->availability->capacity(
                $this->leMasculin,
                $service,
                '2026-08-10 10:00:00'
            )
        );
    }

    public function test_requested_service_must_fit_inside_working_hours(): void
    {
        $service = $this->createService(
            $this->leMasculin,
            'Long service',
            60
        );

        $employee = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'EMPLOYEE'
        );

        $this->assertTrue(
            $this->availability->isEmployeeAvailable(
                $employee,
                $service,
                '2026-08-10 11:00:00'
            )
        );

        $this->assertFalse(
            $this->availability->isEmployeeAvailable(
                $employee,
                $service,
                '2026-08-10 11:30:00'
            )
        );

        $this->assertFalse(
            $this->availability->isEmployeeAvailable(
                $employee,
                $service,
                '2026-08-10 07:30:00'
            )
        );
    }

    public function test_overlapping_unavailability_blocks_only_the_employee(): void
    {
        $service = $this->createService(
            $this->leMasculin,
            'Massage',
            60
        );

        $blocked = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'BLOCKED'
        );

        $free = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'FREE'
        );

        EmployeeUnavailability::query()->create([
            'employee_id' => $blocked->id,
            'starts_at' => '2026-08-10 10:30:00',
            'ends_at' => '2026-08-10 12:00:00',
            'type' => 'absence',
        ]);

        $available = $this->availability->availableEmployees(
            $this->leMasculin,
            $service,
            '2026-08-10 10:00:00'
        );

        $this->assertFalse($available->contains($blocked));
        $this->assertTrue($available->contains($free));
        $this->assertSame(1, $available->count());
    }

    public function test_unavailability_boundaries_do_not_create_false_overlap(): void
    {
        $service = $this->createService(
            $this->leMasculin,
            'Massage',
            60
        );

        $employee = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'EMPLOYEE'
        );

        EmployeeUnavailability::query()->create([
            'employee_id' => $employee->id,
            'starts_at' => '2026-08-10 08:00:00',
            'ends_at' => '2026-08-10 10:00:00',
            'type' => 'pause',
        ]);

        $this->assertTrue(
            $this->availability->isEmployeeAvailable(
                $employee,
                $service,
                '2026-08-10 10:00:00'
            )
        );
    }

    public function test_overlapping_reservation_uses_reserved_service_duration(): void
    {
        $requestedService = $this->createService(
            $this->leMasculin,
            'Requested',
            45
        );

        $existingService = $this->createService(
            $this->leMasculin,
            'Existing',
            90
        );

        $blocked = $this->createQualifiedEmployee(
            $this->leMasculin,
            $requestedService,
            'BLOCKED'
        );

        $free = $this->createQualifiedEmployee(
            $this->leMasculin,
            $requestedService,
            'FREE'
        );

        Reservation::query()->create([
            'salon_id' => $this->leMasculin->id,
            'client_id' => $this->client->id,
            'service_id' => $existingService->id,
            'employee_id' => $blocked->id,
            'scheduled_at' => '2026-08-10 09:30:00',
            'status' => 'confirmed',
            'notes' => 'Existing reservation',
            'total_price' => $existingService->price,
        ]);

        $available = $this->availability->availableEmployees(
            $this->leMasculin,
            $requestedService,
            '2026-08-10 10:30:00'
        );

        $this->assertFalse($available->contains($blocked));
        $this->assertTrue($available->contains($free));
        $this->assertSame(1, $available->count());
    }

    public function test_cancelled_and_no_show_reservations_do_not_block(): void
    {
        $service = $this->createService(
            $this->leMasculin,
            'Massage',
            60
        );

        $cancelledEmployee = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'CANCELLED'
        );

        $noShowEmployee = $this->createQualifiedEmployee(
            $this->leMasculin,
            $service,
            'NO-SHOW'
        );

        foreach ([
            [$cancelledEmployee, 'cancelled'],
            [$noShowEmployee, 'no-show'],
        ] as [$employee, $status]) {
            Reservation::query()->create([
                'salon_id' => $this->leMasculin->id,
                'client_id' => $this->client->id,
                'service_id' => $service->id,
                'employee_id' => $employee->id,
                'scheduled_at' => '2026-08-10 10:00:00',
                'status' => $status,
                'notes' => 'Non-blocking reservation',
                'total_price' => $service->price,
            ]);
        }

        $this->assertSame(
            2,
            $this->availability->capacity(
                $this->leMasculin,
                $service,
                '2026-08-10 10:00:00'
            )
        );
    }

    public function test_service_from_another_salon_is_rejected(): void
    {
        $service = $this->createService(
            $this->sabEsthetic,
            'Other salon service',
            45
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'The requested service does not belong to the salon.'
        );

        $this->availability->availableEmployees(
            $this->leMasculin,
            $service,
            '2026-08-10 10:00:00'
        );
    }

    private function createQualifiedEmployee(
        Salon $salon,
        Service $service,
        string $prefix,
        bool $isActive = true
    ): Employee {
        $employee = $this->createEmployee(
            $salon,
            $prefix,
            $isActive
        );

        $employee->services()->attach($service->id);

        EmployeeWorkingHour::query()->create([
            'employee_id' => $employee->id,
            'day_of_week' => 1,
            'start_time' => '08:00:00',
            'end_time' => '12:00:00',
            'is_active' => true,
        ]);

        return $employee;
    }

    private function createEmployee(
        Salon $salon,
        string $prefix,
        bool $isActive = true
    ): Employee {
        return Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Availability',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => $isActive,
        ]);
    }

    private function createService(
        Salon $salon,
        string $prefix,
        int $duration
    ): Service {
        return Service::query()->create([
            'salon_id' => $salon->id,
            'name' => $prefix.' '.Str::random(8),
            'description' => 'Availability service test',
            'price' => 5000,
            'duration_minutes' => $duration,
            'is_active' => true,
        ]);
    }
}
