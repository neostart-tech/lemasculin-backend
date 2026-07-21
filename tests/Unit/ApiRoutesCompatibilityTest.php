<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ApiRoutesCompatibilityTest extends TestCase
{
    public function test_existing_public_reservation_routes_are_preserved(): void
    {
        $routes = file_get_contents(dirname(__DIR__, 2).'/routes/api.php');

        $this->assertStringContainsString("Route::post('/public/reservations'", $routes);
        $this->assertStringContainsString("Route::get('/public/slots'", $routes);
    }

    public function test_existing_referral_routes_are_preserved(): void
    {
        $routes = file_get_contents(dirname(__DIR__, 2).'/routes/api.php');

        $this->assertStringContainsString("Route::get('/referrals'", $routes);
        $this->assertStringContainsString("Route::post('/referrals'", $routes);
        $this->assertStringContainsString("Route::post('/referrals/{referral}/convert'", $routes);
    }
}
