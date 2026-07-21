<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MultiSalonBookingScopeTest extends TestCase
{
    public function test_public_booking_queries_are_scoped_by_salon(): void
    {
        $controller = file_get_contents(dirname(__DIR__, 2).'/app/Http/Controllers/PublicReservationController.php');

        $this->assertGreaterThanOrEqual(4, substr_count($controller, "where('salon_id', \$salon->id)"));
        $this->assertStringContainsString("'salon_id' => \$salon->id", $controller);
    }

    public function test_internal_salon_id_is_hidden_from_existing_payloads(): void
    {
        foreach (['Employee', 'Service', 'Reservation'] as $model) {
            $source = file_get_contents(dirname(__DIR__, 2)."/app/Models/{$model}.php");

            $this->assertStringContainsString('protected $hidden', $source);
            $this->assertStringContainsString("'salon_id'", $source);
        }
    }

    public function test_api_routes_file_keeps_existing_booking_routes(): void
    {
        $routes = file_get_contents(dirname(__DIR__, 2).'/routes/api.php');

        $this->assertStringContainsString("Route::post('/public/reservations'", $routes);
        $this->assertStringContainsString("Route::get('/public/slots'", $routes);
    }
}
