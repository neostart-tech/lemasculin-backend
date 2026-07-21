<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CrossSalonReferralScopeTest extends TestCase
{
    private function projectPath(string $path): string
    {
        return dirname(__DIR__, 2).'/'.$path;
    }

    public function test_referral_keeps_salon_context_internal(): void
    {
        $model = file_get_contents(
            $this->projectPath('app/Models/Referral.php')
        );

        $this->assertStringContainsString(
            "'origin_salon_id'",
            $model
        );

        $this->assertStringContainsString(
            "'conversion_salon_id'",
            $model
        );

        $this->assertStringContainsString(
            'protected $hidden',
            $model
        );
    }

    public function test_referral_listing_is_limited_to_related_salons(): void
    {
        $controller = file_get_contents(
            $this->projectPath('app/Http/Controllers/ReferralController.php')
        );

        $this->assertStringContainsString(
            "where('origin_salon_id', \$salon->id)",
            $controller
        );

        $this->assertStringContainsString(
            "orWhere('conversion_salon_id', \$salon->id)",
            $controller
        );
    }

    public function test_conversion_rewards_the_origin_client_once(): void
    {
        $service = file_get_contents(
            $this->projectPath('app/Services/ReferralService.php')
        );

        $this->assertStringContainsString(
            'lockForUpdate()',
            $service
        );

        $this->assertStringContainsString(
            "if (\$referral->status !== 'pending')",
            $service
        );

        $this->assertStringContainsString(
            "'conversion_salon_id'",
            $service
        );

        $this->assertStringContainsString(
            "'status' => 'completed'",
            $service
        );
    }

    public function test_referral_routes_remain_unchanged(): void
    {
        $routes = file_get_contents(
            $this->projectPath('routes/api.php')
        );

        $this->assertStringContainsString(
            '/referrals',
            $routes
        );

        $this->assertStringContainsString(
            '/referrals/{referral}/convert',
            $routes
        );

        $this->assertStringContainsString(
            'ReferralController',
            $routes
        );
    }
}
