<?php

namespace Tests\Feature;

use App\Models\Salon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExplicitSalonHeaderResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_explicit_salon_header_fails_closed(): void
    {
        $this->defaultSalon();

        $this
            ->withHeader(
                'X-Salon-Slug',
                'missing-salon'
            )
            ->getJson(
                '/api/public/reservation-settings'
            )
            ->assertNotFound();
    }

    public function test_missing_salon_header_keeps_historical_default(): void
    {
        $this->defaultSalon();

        $this
            ->getJson(
                '/api/public/reservation-settings'
            )
            ->assertOk();
    }

    private function defaultSalon(): Salon
    {
        return Salon::query()->updateOrCreate(
            [
                'slug' => 'le-masculin',
            ],
            [
                'name' => 'Le Masculin',
                'domain' => null,
                'is_default' => true,
                'is_active' => true,
                'settings' => [
                    'timezone' => 'Africa/Lome',
                ],
            ]
        );
    }
}
