<?php

namespace Tests\Feature;

use App\Models\Gateway;
use App\Services\CashPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CashPayGatewaySyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_gateway_missing_from_remote_catalog_is_deactivated(): void
    {
        Gateway::query()->create([
            'semoa_id' => 7,
            'reference' => 'TMONEY',
            'libelle' => 'T-Money',
            'methode' => 'mobile_money',
            'psp' => 'Togocom',
            'logo_url' => null,
            'actif' => true,
        ]);

        Gateway::query()->create([
            'semoa_id' => 8,
            'reference' => 'FLOOZ',
            'libelle' => 'Flooz',
            'methode' => 'mobile_money',
            'psp' => 'Moov Africa',
            'logo_url' => null,
            'actif' => true,
        ]);

        $service = $this->serviceReturning([
            $this->remoteGateway(
                id: 7,
                reference: 'TMONEY',
                label: 'T-Money',
                psp: 'Togocom'
            ),
        ]);

        $service->syncGateways();

        $this->assertDatabaseHas('gateways', [
            'semoa_id' => 7,
            'actif' => true,
        ]);

        $this->assertDatabaseHas('gateways', [
            'semoa_id' => 8,
            'actif' => false,
        ]);
    }

    public function test_returned_gateway_is_reactivated_and_refreshed(): void
    {
        Gateway::query()->create([
            'semoa_id' => 7,
            'reference' => 'OLD',
            'libelle' => 'Old label',
            'methode' => 'old',
            'psp' => 'Old PSP',
            'logo_url' => null,
            'actif' => false,
        ]);

        $service = $this->serviceReturning([
            $this->remoteGateway(
                id: 7,
                reference: 'TMONEY',
                label: 'T-Money',
                psp: 'Togocom',
                logoUrl: 'https://cashpay.example.test/tmoney.png'
            ),
        ]);

        $service->syncGateways();

        $this->assertDatabaseHas('gateways', [
            'semoa_id' => 7,
            'reference' => 'TMONEY',
            'libelle' => 'T-Money',
            'methode' => 'mobile_money',
            'psp' => 'Togocom',
            'logo_url' => 'https://cashpay.example.test/tmoney.png',
            'actif' => true,
        ]);
    }

    public function test_new_remote_gateway_is_created_active(): void
    {
        $service = $this->serviceReturning([
            $this->remoteGateway(
                id: 42,
                reference: 'NEW',
                label: 'New gateway',
                psp: 'Provider'
            ),
        ]);

        $service->syncGateways();

        $this->assertDatabaseHas('gateways', [
            'semoa_id' => 42,
            'reference' => 'NEW',
            'libelle' => 'New gateway',
            'actif' => true,
        ]);
    }

    public function test_remote_failure_preserves_existing_catalog(): void
    {
        Gateway::query()->create([
            'semoa_id' => 7,
            'reference' => 'TMONEY',
            'libelle' => 'T-Money',
            'methode' => 'mobile_money',
            'psp' => 'Togocom',
            'logo_url' => null,
            'actif' => true,
        ]);

        $service = Mockery::mock(
            CashPayService::class
        )->makePartial();

        $service->shouldReceive('getGateways')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'cashpay-catalog-unavailable'
                )
            );

        try {
            $service->syncGateways();

            $this->fail(
                'CashPay catalog failure must propagate.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'cashpay-catalog-unavailable',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('gateways', [
            'semoa_id' => 7,
            'reference' => 'TMONEY',
            'actif' => true,
        ]);

        $this->assertDatabaseCount(
            'gateways',
            1
        );
    }

    private function serviceReturning(
        array $gateways
    ): CashPayService {
        $service = Mockery::mock(
            CashPayService::class
        )->makePartial();

        $service->shouldReceive('getGateways')
            ->once()
            ->andReturn($gateways);

        return $service;
    }

    private function remoteGateway(
        int $id,
        string $reference,
        string $label,
        string $psp,
        ?string $logoUrl = null
    ): array {
        return [
            'id' => $id,
            'reference' => $reference,
            'libelle' => $label,
            'methode' => 'mobile_money',
            'psp' => [
                'libelle' => $psp,
                'logo_url' => $logoUrl,
            ],
        ];
    }
}
