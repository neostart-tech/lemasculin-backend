<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeWorkingHour;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeAvailabilityAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private Salon $otherSalon;
    private User $admin;
    private User $manager;
    private User $staff;
    private Employee $employee;
    private Employee $otherEmployee;
    private Service $service;
    private Service $otherService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->otherSalon = Salon::query()->create([
            'name' => 'Sab Esthetic',
            'slug' => 'sab-esthetic',
            'is_active' => true,
            'is_default' => false,
            'settings' => ['timezone' => 'Africa/Lome'],
        ]);

        $this->admin = $this->createUser($this->salon, 'admin');
        $this->manager = $this->createUser($this->salon, 'manager');
        $this->staff = $this->createUser($this->salon, 'staff');

        $this->employee = $this->createEmployee(
            $this->salon,
            'EMPLOYEE'
        );

        $this->otherEmployee = $this->createEmployee(
            $this->otherSalon,
            'OTHER'
        );

        $this->service = $this->createService(
            $this->salon,
            'SERVICE'
        );

        $this->otherService = $this->createService(
            $this->otherSalon,
            'OTHER'
        );
    }

    public function test_routes_require_authentication_and_authorized_role(): void
    {
        $this->getJson(
            "/api/employees/{$this->employee->id}/availability"
        )->assertUnauthorized();

        Sanctum::actingAs($this->staff);

        $this->getJson(
            "/api/employees/{$this->employee->id}/availability"
        )->assertForbidden();
    }

    public function test_admin_can_read_configuration_without_internal_salon_ids(): void
    {
        $this->employee->services()->attach($this->service->id);

        $this->employee->workingHours()->create([
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson(
            "/api/employees/{$this->employee->id}/availability"
        )
            ->assertOk()
            ->assertJsonPath('employee.id', $this->employee->id)
            ->assertJsonMissingPath('employee.salon_id')
            ->assertJsonMissingPath('services.0.salon_id')
            ->assertJsonMissingPath('working_hours.0.salon_id');
    }

    public function test_manager_can_replace_services_from_same_salon(): void
    {
        Sanctum::actingAs($this->manager);

        $this->putJson(
            "/api/employees/{$this->employee->id}/services",
            ['services' => [$this->service->id]]
        )
            ->assertOk()
            ->assertJsonPath('services.0.id', $this->service->id)
            ->assertJsonMissingPath('services.0.salon_id');

        $this->assertDatabaseHas('employee_service', [
            'salon_id' => $this->salon->id,
            'employee_id' => $this->employee->id,
            'service_id' => $this->service->id,
        ]);
    }

    public function test_cross_salon_service_is_rejected_and_existing_configuration_is_preserved(): void
    {
        $this->employee->services()->attach($this->service->id);

        Sanctum::actingAs($this->admin);

        $this->putJson(
            "/api/employees/{$this->employee->id}/services",
            ['services' => [$this->otherService->id]]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('services');

        $this->assertDatabaseHas('employee_service', [
            'employee_id' => $this->employee->id,
            'service_id' => $this->service->id,
        ]);

        $this->assertDatabaseMissing('employee_service', [
            'employee_id' => $this->employee->id,
            'service_id' => $this->otherService->id,
        ]);
    }

    public function test_working_hours_are_replaced_transactionally(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson(
            "/api/employees/{$this->employee->id}/working-hours",
            [
                'working_hours' => [
                    [
                        'day_of_week' => 1,
                        'start_time' => '09:00',
                        'end_time' => '12:00',
                        'is_active' => true,
                    ],
                    [
                        'day_of_week' => 1,
                        'start_time' => '14:00',
                        'end_time' => '18:00',
                        'is_active' => true,
                    ],
                ],
            ]
        )
            ->assertOk()
            ->assertJsonCount(2, 'working_hours')
            ->assertJsonMissingPath('working_hours.0.salon_id');

        $this->assertDatabaseCount('employee_working_hours', 2);
    }

    public function test_overlapping_hours_are_rejected_without_deleting_existing_hours(): void
    {
        EmployeeWorkingHour::query()->create([
            'employee_id' => $this->employee->id,
            'day_of_week' => 1,
            'start_time' => '08:00:00',
            'end_time' => '12:00:00',
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(
            "/api/employees/{$this->employee->id}/working-hours",
            [
                'working_hours' => [
                    [
                        'day_of_week' => 1,
                        'start_time' => '09:00',
                        'end_time' => '13:00',
                        'is_active' => true,
                    ],
                    [
                        'day_of_week' => 1,
                        'start_time' => '12:00',
                        'end_time' => '16:00',
                        'is_active' => true,
                    ],
                ],
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('working_hours');

        $this->assertDatabaseCount('employee_working_hours', 1);

        $this->assertDatabaseHas('employee_working_hours', [
            'employee_id' => $this->employee->id,
            'start_time' => '08:00:00',
            'end_time' => '12:00:00',
        ]);
    }

    public function test_admin_can_create_list_and_delete_unavailability(): void
    {
        Sanctum::actingAs($this->admin);

        $create = $this->postJson(
            "/api/employees/{$this->employee->id}/unavailabilities",
            [
                'starts_at' => '2026-08-10 10:00:00',
                'ends_at' => '2026-08-10 12:00:00',
                'type' => 'absence',
                'reason' => 'Rendez-vous',
            ]
        );

        $create
            ->assertCreated()
            ->assertJsonPath('employee_id', $this->employee->id)
            ->assertJsonPath('created_by', $this->admin->id)
            ->assertJsonMissingPath('salon_id');

        $unavailabilityId = $create->json('id');

        $this->getJson(
            "/api/employees/{$this->employee->id}/unavailabilities"
        )
            ->assertOk()
            ->assertJsonPath('0.id', $unavailabilityId)
            ->assertJsonMissingPath('0.salon_id');

        $this->deleteJson(
            "/api/employees/{$this->employee->id}"
            ."/unavailabilities/{$unavailabilityId}"
        )->assertNoContent();

        $this->assertDatabaseMissing('employee_unavailabilities', [
            'id' => $unavailabilityId,
        ]);
    }

    public function test_employee_from_another_salon_is_not_visible(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson(
            "/api/employees/{$this->otherEmployee->id}/availability"
        )->assertNotFound();

        $this->postJson(
            "/api/employees/{$this->otherEmployee->id}/unavailabilities",
            [
                'starts_at' => '2026-08-10 10:00:00',
                'ends_at' => '2026-08-10 12:00:00',
                'type' => 'absence',
            ]
        )->assertNotFound();

        $this->assertDatabaseCount('employee_unavailabilities', 0);
    }

    private function createUser(Salon $salon, string $role): User
    {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
        ]);
    }

    private function createEmployee(
        Salon $salon,
        string $prefix
    ): Employee {
        return Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Administration',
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
            'description' => 'Administration test service',
            'price' => 5000,
            'duration_minutes' => 45,
            'is_active' => true,
        ]);
    }
}
