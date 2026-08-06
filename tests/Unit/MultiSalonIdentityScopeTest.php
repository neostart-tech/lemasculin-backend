<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MultiSalonIdentityScopeTest extends TestCase
{
    private function projectPath(string $path): string
    {
        return dirname(__DIR__, 2).'/'.$path;
    }

    public function test_client_and_user_payloads_keep_salon_id_internal(): void
    {
        $user = file_get_contents($this->projectPath('app/Models/User.php'));
        $client = file_get_contents($this->projectPath('app/Models/Client.php'));

        $this->assertStringContainsString("'salon_id'", $user);
        $this->assertStringContainsString("'salon_id'", $client);
        $this->assertStringContainsString('protected $hidden', $user);
        $this->assertStringContainsString('protected $hidden', $client);
    }

    public function test_admin_identity_queries_are_scoped_by_authenticated_salon(): void
    {
        $clientController = file_get_contents(
            $this->projectPath('app/Http/Controllers/ClientController.php')
        );

        $userController = file_get_contents(
            $this->projectPath('app/Http/Controllers/UserController.php')
        );

        $employeeController = file_get_contents(
            $this->projectPath('app/Http/Controllers/EmployeeController.php')
        );

        $this->assertStringContainsString(
            "->where('salon_id', \$salon->id)",
            $clientController
        );

        $this->assertStringContainsString(
            "->where('salon_id', \$salon->id)",
            $userController
        );

        $this->assertStringContainsString(
            "->where('salon_id', \$salon->id)",
            $employeeController
        );
    }

    public function test_public_client_lookup_is_scoped_by_salon(): void
    {
        $controller = file_get_contents(
            $this->projectPath(
                'app/Http/Controllers/'
                .'PublicReservationController.php'
            )
        );

        $bookingService = file_get_contents(
            $this->projectPath(
                'app/Services/'
                .'PublicReservationBookingService.php'
            )
        );

        $this->assertStringContainsString(
            'PublicReservationBookingService',
            $controller
        );

        $this->assertStringContainsString(
            'Client::query()->firstOrCreate',
            $bookingService
        );

        $this->assertStringContainsString(
            "'salon_id' => \$salon->id",
            $bookingService
        );

        $this->assertStringContainsString(
            "'phone' => \$data['tel']",
            $bookingService
        );
    }

    public function test_api_routes_are_unchanged(): void
    {
        $routes = file_get_contents(
            $this->projectPath('routes/api.php')
        );

        $this->assertStringContainsString(
            "Route::apiResource('clients'",
            $routes
        );

        $this->assertStringContainsString(
            "Route::apiResource('users'",
            $routes
        );

        $this->assertStringContainsString(
            "Route::apiResource('employees'",
            $routes
        );
    }
}
