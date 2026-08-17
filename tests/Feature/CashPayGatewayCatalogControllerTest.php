<?php

namespace Tests\Feature;

use App\Http\Controllers\gateways\GatewayController;
use App\Models\Gateway;
use App\Services\CashPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CashPayGatewayCatalogControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_local_catalog_does_not_call_cashpay(): void
    {
        $this->createGateway(
            semoaId: 7,
            active: true
        );

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldNotReceive(
            'syncGateways'
        );

        $data = $this->resolvedCatalog(
            $cashPay
        );

        $this->assertCount(1, $data);
        $this->assertSame(
            7,
            $data[0]['semoa_id']
        );
    }

    public function test_stale_local_catalog_is_refreshed_before_response(): void
    {
        $gateway = $this->createGateway(
            semoaId: 7,
            active: true
        );

        DB::table('gateways')
            ->where('id', $gateway->id)
            ->update([
                'updated_at' => now()->subHours(25),
            ]);

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldReceive('syncGateways')
            ->once()
            ->andReturnUsing(function (): void {
                Gateway::query()
                    ->where('semoa_id', 7)
                    ->update([
                        'libelle' => 'T-Money refreshed',
                    ]);
            });

        $data = $this->resolvedCatalog(
            $cashPay
        );

        $this->assertCount(1, $data);
        $this->assertSame(
            'T-Money refreshed',
            $data[0]['libelle']
        );
    }

    public function test_stale_catalog_falls_back_to_active_local_cache_when_cashpay_is_unavailable(): void
    {
        $gateway = $this->createGateway(
            semoaId: 7,
            active: true
        );

        DB::table('gateways')
            ->where('id', $gateway->id)
            ->update([
                'updated_at' => now()->subHours(25),
            ]);

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldReceive('syncGateways')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'cashpay-catalog-secret-error'
                )
            );

        $data = $this->resolvedCatalog(
            $cashPay
        );

        $this->assertCount(1, $data);
        $this->assertSame(
            7,
            $data[0]['semoa_id']
        );
        $this->assertTrue(
            $data[0]['actif']
        );
    }

    public function test_empty_catalog_returns_generic_service_unavailable_when_cashpay_is_unavailable(): void
    {
        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldReceive('syncGateways')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'cashpay-private-token-should-not-leak'
                )
            );

        $controller = app(
            GatewayController::class
        );

        $response = $controller->index(
            $cashPay
        );

        $this->assertSame(
            503,
            $response->getStatusCode()
        );

        $this->assertSame(
            [
                'error' => (
                    'Les moyens de paiement sont '
                    .'temporairement indisponibles.'
                ),
            ],
            $response->getData(true)
        );

        $this->assertStringNotContainsString(
            'cashpay-private-token-should-not-leak',
            $response->getContent()
        );

        $this->assertDatabaseCount(
            'gateways',
            0
        );
    }

    public function test_catalog_response_exposes_only_active_gateways(): void
    {
        $this->createGateway(
            semoaId: 7,
            active: true
        );

        $this->createGateway(
            semoaId: 8,
            active: false
        );

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldNotReceive(
            'syncGateways'
        );

        $data = $this->resolvedCatalog(
            $cashPay
        );

        $this->assertCount(1, $data);
        $this->assertSame(
            7,
            $data[0]['semoa_id']
        );
    }

    private function resolvedCatalog(
        CashPayService $cashPay
    ): array {
        $controller = app(
            GatewayController::class
        );

        return $controller
            ->index($cashPay)
            ->resolve(request());
    }

    private function createGateway(
        int $semoaId,
        bool $active
    ): Gateway {
        return Gateway::query()->create([
            'semoa_id' => $semoaId,
            'reference' => 'GW-'.$semoaId,
            'libelle' => 'Gateway '.$semoaId,
            'methode' => 'mobile_money',
            'psp' => 'CashPay',
            'logo_url' => null,
            'actif' => $active,
        ]);
    }
}
