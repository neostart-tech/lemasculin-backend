<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MultiSalonOperationalScopeTest extends TestCase
{
    private function projectPath(string $path): string
    {
        return dirname(__DIR__, 2).'/'.$path;
    }

    public function test_operational_models_hide_internal_salon_id(): void
    {
        foreach ([
            'Payment', 'Order', 'StockItem', 'StockMovement',
            'DailyAccount', 'Subscription', 'Report',
        ] as $model) {
            $content = file_get_contents($this->projectPath("app/Models/{$model}.php"));
            $this->assertStringContainsString("'salon_id'", $content);
            $this->assertStringContainsString('protected $hidden', $content);
        }
    }

    public function test_financial_and_stock_queries_are_scoped(): void
    {
        foreach ([
            'app/Http/Controllers/DailyAccountController.php',
            'app/Http/Controllers/ReportController.php',
            'app/Http/Controllers/StockController.php',
            'app/Http/Controllers/SubscriptionController.php',
            'app/Http/Controllers/Paiements/PaiementController.php',
        ] as $path) {
            $content = file_get_contents($this->projectPath($path));
            $this->assertStringContainsString("where('salon_id'", $content);
        }
    }

    public function test_order_creation_assigns_authenticated_salon(): void
    {
        $controller = file_get_contents(
            $this->projectPath(
                'app/Http/Controllers/commandes/CommandeController.php'
            )
        );

        $service = file_get_contents(
            $this->projectPath(
                'app/Services/OrderCreationService.php'
            )
        );

        $this->assertStringContainsString(
            '$user = $request->user();',
            $controller
        );

        $this->assertStringContainsString(
            '->createPendingOrder(',
            $controller
        );

        $this->assertStringContainsString(
            '$salonId = (int) $user->salon_id;',
            $service
        );

        $this->assertStringContainsString(
            "'salon_id' => \$salonId",
            $service
        );
    }

    public function test_operational_api_routes_remain_available(): void
    {
        $routes = file_get_contents(
            $this->projectPath('routes/api.php')
        );

        foreach ([
            "Route::apiResource('stock'",
            "Route::apiResource('subscriptions'",
            "Route::get('/daily-accounts'",
            "Route::get('/reports'",
        ] as $route) {
            $this->assertStringContainsString(
                $route,
                $routes
            );
        }

        $this->assertStringContainsString(
            "Route::apiResource(",
            $routes
        );

        $this->assertStringContainsString(
            "'payments',",
            $routes
        );

        /*
         * Verify the route contract without depending on whether the
         * Route::apiResource declaration is formatted on one or many lines.
         */
        $this->assertMatchesRegularExpression(
            "/->only\\(\\s*\\[\\s*'index'\\s*,\\s*'store'\\s*,\\s*'show'\\s*\\]\\s*\\);/",
            $routes
        );
    }
}
