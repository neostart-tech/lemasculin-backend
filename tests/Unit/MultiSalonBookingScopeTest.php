<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MultiSalonBookingScopeTest extends TestCase
{
    public function test_public_booking_queries_are_scoped_by_salon(): void
    {
        $controller = file_get_contents(
            dirname(__DIR__, 2)
            .'/app/Http/Controllers/PublicReservationController.php'
        );

        $bookingService = file_get_contents(
            dirname(__DIR__, 2)
            .'/app/Services/PublicReservationBookingService.php'
        );

        $availabilityService = file_get_contents(
            dirname(__DIR__, 2)
            .'/app/Services/EmployeeAvailabilityService.php'
        );

        $this->assertStringContainsString(
            'PublicReservationBookingService',
            $controller
        );

        $this->assertStringContainsString(
            "where('salon_id', \$salon->id)",
            $controller
        );

        $this->assertStringContainsString(
            "where('salon_id', \$salon->id)",
            $bookingService
        );

        $this->assertStringContainsString(
            "'salon_id' => \$salon->id",
            $bookingService
        );

        $this->assertStringContainsString(
            "where('salon_id', \$salon->id)",
            $availabilityService
        );

        $this->assertStringContainsString(
            "where('reservations.salon_id', \$salon->id)",
            $availabilityService
        );
    }

    public function test_internal_salon_id_is_hidden_from_existing_payloads(): void
    {
        foreach (['Employee', 'Service', 'Reservation'] as $model) {
            $source = file_get_contents(
                dirname(__DIR__, 2)."/app/Models/{$model}.php"
            );

            $this->assertStringContainsString(
                'protected $hidden',
                $source
            );

            $this->assertStringContainsString(
                "'salon_id'",
                $source
            );
        }
    }

    public function test_api_routes_file_keeps_existing_booking_routes(): void
    {
        $routes = file_get_contents(
            dirname(__DIR__, 2).'/routes/api.php'
        );

        $this->assertStringContainsString(
            "Route::post('/public/reservations'",
            $routes
        );

        $this->assertStringContainsString(
            "Route::get('/public/slots'",
            $routes
        );
    }
}
