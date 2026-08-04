<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeUnavailability;
use App\Models\EmployeeWorkingHour;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class EmployeeAvailabilityRelationsTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;
    private Salon $sabEsthetic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->sabEsthetic = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);
    }

    public function test_employee_can_receive_a_service_from_the_same_salon(): void
    {
        $employee = $this->createEmployee($this->leMasculin, 'EMP');
        $service = $this->createService($this->leMasculin, 'SERVICE');

        $employee->services()->attach($service->id);

        $this->assertDatabaseHas('employee_service', [
            'salon_id' => $this->leMasculin->id,
            'employee_id' => $employee->id,
            'service_id' => $service->id,
        ]);

        $assignedService = $employee
            ->fresh()
            ->services()
            ->firstOrFail();

        $this->assertSame($service->id, $assignedService->id);
        $this->assertArrayNotHasKey(
            'salon_id',
            $assignedService->pivot->toArray()
        );

        $this->assertTrue(
            $service->fresh()->employees->contains($employee)
        );
    }

    public function test_employee_cannot_receive_a_service_from_another_salon(): void
    {
        $employee = $this->createEmployee($this->leMasculin, 'EMP');
        $service = $this->createService($this->sabEsthetic, 'SERVICE');

        try {
            $employee->services()->attach($service->id);

            $this->fail(
                'A cross-salon service assignment was accepted.'
            );
        } catch (LogicException $exception) {
            $this->assertSame(
                'Employee and service must belong to the same salon.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('employee_service', [
            'employee_id' => $employee->id,
            'service_id' => $service->id,
        ]);
    }

    public function test_working_hours_inherit_and_protect_employee_salon(): void
    {
        $employee = $this->createEmployee($this->leMasculin, 'EMP');

        $workingHour = $employee->workingHours()->create([
            'day_of_week' => 1,
            'start_time' => '08:00:00',
            'end_time' => '12:00:00',
            'is_active' => true,
        ]);

        $this->assertSame(
            $this->leMasculin->id,
            $workingHour->salon_id
        );

        $this->assertTrue($workingHour->is_active);
        $this->assertSame(1, $workingHour->day_of_week);
        $this->assertTrue(
            $this->leMasculin
                ->workingHours()
                ->whereKey($workingHour->id)
                ->exists()
        );

        try {
            EmployeeWorkingHour::query()->create([
                'salon_id' => $this->sabEsthetic->id,
                'employee_id' => $employee->id,
                'day_of_week' => 2,
                'start_time' => '08:00:00',
                'end_time' => '12:00:00',
                'is_active' => true,
            ]);

            $this->fail(
                'Cross-salon working hours were accepted.'
            );
        } catch (LogicException $exception) {
            $this->assertSame(
                'Working hours must belong to the employee salon.',
                $exception->getMessage()
            );
        }
    }

    public function test_unavailability_inherits_salon_and_validates_creator(): void
    {
        $employee = $this->createEmployee($this->leMasculin, 'EMP');

        $creator = $this->createUser(
            $this->leMasculin,
            'MANAGER'
        );

        $otherSalonUser = $this->createUser(
            $this->sabEsthetic,
            'OTHER'
        );

        $unavailability = $employee->unavailabilities()->create([
            'starts_at' => '2026-08-05 08:00:00',
            'ends_at' => '2026-08-05 12:00:00',
            'type' => 'absence',
            'reason' => 'Test',
            'created_by' => $creator->id,
        ]);

        $this->assertSame(
            $this->leMasculin->id,
            $unavailability->salon_id
        );

        $this->assertSame(
            $creator->id,
            $unavailability->createdBy->id
        );

        $this->assertTrue(
            $creator
                ->createdEmployeeUnavailabilities()
                ->whereKey($unavailability->id)
                ->exists()
        );

        $this->assertTrue(
            $this->leMasculin
                ->employeeUnavailabilities()
                ->whereKey($unavailability->id)
                ->exists()
        );

        try {
            EmployeeUnavailability::query()->create([
                'employee_id' => $employee->id,
                'starts_at' => '2026-08-06 08:00:00',
                'ends_at' => '2026-08-06 12:00:00',
                'type' => 'absence',
                'created_by' => $otherSalonUser->id,
            ]);

            $this->fail(
                'A creator from another salon was accepted.'
            );
        } catch (LogicException $exception) {
            $this->assertSame(
                'The unavailability creator must belong to the employee salon.',
                $exception->getMessage()
            );
        }
    }

    private function createEmployee(
        Salon $salon,
        string $prefix
    ): Employee {
        return Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Availability',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => true,
        ]);
    }

    private function createService(
        Salon $salon,
        string $prefix
    ): Service {
        return Service::query()->create([
            'salon_id' => $salon->id,
            'name' => $prefix.' '.Str::random(8),
            'description' => 'Availability test service',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);
    }

    private function createUser(
        Salon $salon,
        string $prefix
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => $prefix.' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => 'manager',
        ]);
    }
}
