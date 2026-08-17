<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SubscriptionPlanController;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Employee;
use App\Models\EmployeePermission;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BackendCompletionSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_client_count_is_scoped_to_authenticated_salon(): void
    {
        [$salonA, $salonB] = $this->salons();
        $admin = $this->user($salonA, 'admin');

        $category = ClientCategory::query()->create([
            'name' => 'Stat '.Str::random(8),
            'description' => null,
            'color' => '#000000',
            'discount_percentage' => 0,
        ]);

        $this->client($salonA, $category, 'A');
        $this->client($salonB, $category, 'B1');
        $this->client($salonB, $category, 'B2');

        Sanctum::actingAs($admin);

        $this->getJson('/api/stats/dashboard')
            ->assertOk()
            ->assertJsonPath('clients_count', 1);
    }

    public function test_stat_service_scopes_tenant_metrics(): void
    {
        $source = file_get_contents(app_path('Services/StatService.php'));

        $this->assertStringContainsString(
            'getDashboardSummary(int $salonId)',
            $source
        );

        $this->assertGreaterThanOrEqual(
            10,
            substr_count($source, "->where('salon_id', \$salonId)")
        );
    }

    public function test_foreign_employee_permission_is_rejected(): void
    {
        [$salonA, $salonB] = $this->salons();
        $admin = $this->user($salonA, 'admin');
        $foreign = $this->employee($salonB, 'Foreign');

        Sanctum::actingAs($admin);

        $this->postJson('/api/permissions', [
            'employee_id' => $foreign->id,
            'permission_name' => 'manage_stock',
            'granted' => true,
        ])->assertUnprocessable();

        $this->assertFalse(
            EmployeePermission::query()
                ->where('employee_id', $foreign->id)
                ->exists()
        );
    }

    public function test_local_employee_permission_can_be_written(): void
    {
        [$salonA] = $this->salons();
        $admin = $this->user($salonA, 'admin');
        $employee = $this->employee($salonA, 'Local');

        Sanctum::actingAs($admin);

        $this->postJson('/api/permissions', [
            'employee_id' => $employee->id,
            'permission_name' => 'manage_stock',
            'granted' => true,
        ])->assertCreated();

        $this->assertDatabaseHas('employee_permissions', [
            'employee_id' => $employee->id,
            'permission_name' => 'manage_stock',
            'granted' => 1,
        ]);
    }

    public function test_declared_resource_actions_exist(): void
    {
        $expected = [
            ServiceController::class => ['index', 'show', 'store', 'update', 'destroy'],
            ProductCategoryController::class => ['index', 'show', 'store', 'update', 'destroy'],
            SubscriptionController::class => ['index', 'show', 'store', 'update', 'destroy'],
            SubscriptionPlanController::class => ['index', 'show', 'store', 'update', 'destroy'],
        ];

        foreach ($expected as $controller => $methods) {
            foreach ($methods as $method) {
                $this->assertTrue(
                    method_exists($controller, $method),
                    $controller.'::'.$method.' is missing'
                );
            }
        }
    }

    public function test_historical_dead_controllers_are_absent(): void
    {
        $this->assertFileDoesNotExist(
            app_path('Http/Controllers/PaymentController.php')
        );

        $this->assertFileDoesNotExist(
            app_path('Http/Controllers/commandes/commandes/CommandeController.php')
        );

        $routes = file_get_contents(base_path('routes/api.php'));

        $this->assertStringNotContainsString(
            'App\\Http\\Controllers\\PaymentController',
            $routes
        );
    }

    private function salons(): array
    {
        $first = Salon::query()->create([
            'name' => 'Salon A '.Str::random(6),
            'slug' => 'salon-a-'.Str::lower(Str::random(8)),
            'is_active' => true,
            'is_default' => true,
        ]);

        $second = Salon::query()->create([
            'name' => 'Salon B '.Str::random(6),
            'slug' => 'salon-b-'.Str::lower(Str::random(8)),
            'is_active' => true,
            'is_default' => false,
        ]);

        return [$first, $second];
    }

    private function user(Salon $salon, string $role): User
    {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => strtoupper($role).' '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make('test-password'),
            'role' => $role,
            'active' => true,
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function client(
        Salon $salon,
        ClientCategory $category,
        string $prefix
    ): Client {
        return Client::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Stats',
            'email' => Str::uuid().'@example.test',
            'phone' => '+2289'.random_int(1000000, 9999999),
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }

    private function employee(Salon $salon, string $prefix): Employee
    {
        return Employee::query()->create([
            'salon_id' => $salon->id,
            'first_name' => $prefix,
            'last_name' => 'Permission',
            'phone' => 'TEST-'.Str::lower(Str::random(20)),
            'position' => 'staff',
            'is_active' => true,
        ]);
    }
}
