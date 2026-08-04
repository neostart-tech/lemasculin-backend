<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeWorkingHour;
use App\Models\Salon;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeAvailabilityBackfillMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_backfills_only_active_resources_from_same_salon(): void
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $otherSalon = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'is_active' => true,
            'is_default' => false,
        ]);

        $activeService = $this->createService(
            $salon,
            'Active',
            true
        );

        $inactiveService = $this->createService(
            $salon,
            'Inactive',
            false
        );

        $otherSalonService = $this->createService(
            $otherSalon,
            'Other',
            true
        );

        $activeEmployee = $this->createEmployee(
            $salon,
            'ACTIVE',
            true
        );

        $inactiveEmployee = $this->createEmployee(
            $salon,
            'INACTIVE',
            false
        );

        $this->runBackfill();

        $this->assertDatabaseHas('employee_service', [
            'salon_id' => $salon->id,
            'employee_id' => $activeEmployee->id,
            'service_id' => $activeService->id,
        ]);

        $this->assertDatabaseMissing('employee_service', [
            'employee_id' => $activeEmployee->id,
            'service_id' => $inactiveService->id,
        ]);

        $this->assertDatabaseMissing('employee_service', [
            'employee_id' => $activeEmployee->id,
            'service_id' => $otherSalonService->id,
        ]);

        $this->assertDatabaseMissing('employee_service', [
            'employee_id' => $inactiveEmployee->id,
        ]);

        $workingHours = EmployeeWorkingHour::query()
            ->where('employee_id', $activeEmployee->id)
            ->orderBy('day_of_week')
            ->get();

        $this->assertCount(7, $workingHours);
        $this->assertSame(
            range(1, 7),
            $workingHours->pluck('day_of_week')->all()
        );

        foreach ($workingHours as $workingHour) {
            $this->assertSame($salon->id, $workingHour->salon_id);
            $this->assertSame('09:00:00', $workingHour->start_time);
            $this->assertSame('19:00:00', $workingHour->end_time);
            $this->assertTrue($workingHour->is_active);
        }

        $this->assertDatabaseMissing('employee_working_hours', [
            'employee_id' => $inactiveEmployee->id,
        ]);
    }

    public function test_it_preserves_partial_configuration_and_is_idempotent(): void
    {
        $salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $firstService = $this->createService(
            $salon,
            'First',
            true
        );

        $secondService = $this->createService(
            $salon,
            'Second',
            true
        );

        $employee = $this->createEmployee(
            $salon,
            'CONFIGURED',
            true
        );

        $employee->services()->attach($firstService->id);

        $employee->workingHours()->create([
            'day_of_week' => 1,
            'start_time' => '10:00:00',
            'end_time' => '16:00:00',
            'is_active' => true,
        ]);

        $this->runBackfill();
        $this->runBackfill();

        $this->assertSame(
            1,
            $employee->services()->count()
        );

        $this->assertTrue(
            $employee->services()->whereKey($firstService->id)->exists()
        );

        $this->assertFalse(
            $employee->services()->whereKey($secondService->id)->exists()
        );

        $this->assertDatabaseCount('employee_working_hours', 1);

        $this->assertDatabaseHas('employee_working_hours', [
            'salon_id' => $salon->id,
            'employee_id' => $employee->id,
            'day_of_week' => 1,
            'start_time' => '10:00:00',
            'end_time' => '16:00:00',
            'is_active' => true,
        ]);
    }

    private function runBackfill(): void
    {
        $migration = require database_path(
            'migrations/'
            .'2026_08_04_083819_'
            .'backfill_employee_availability_defaults.php'
        );

        $migration->up();
    }

    private function createEmployee(
        Salon $salon,
        string $prefix,
        bool $isActive
    ): Employee {
        return Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Backfill',
            'phone' => 'TEST-'.Str::lower(Str::random(14)),
            'position' => 'staff',
            'is_active' => $isActive,
        ]);
    }

    private function createService(
        Salon $salon,
        string $prefix,
        bool $isActive
    ): Service {
        return Service::query()->create([
            'salon_id' => $salon->id,
            'name' => $prefix.' '.Str::random(8),
            'description' => 'Backfill test service',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => $isActive,
        ]);
    }
}
