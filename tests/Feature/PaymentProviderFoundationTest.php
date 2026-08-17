<?php

namespace Tests\Feature;

use App\Http\Resources\PaiementResource;
use App\Models\Payment;
use App\Payments\PaymentMethod;
use App\Payments\PaymentProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentProviderFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payments_table_has_nullable_payment_provider_column(): void
    {
        $this->assertTrue(
            Schema::hasColumn(
                'payments',
                'payment_provider'
            )
        );

        $columns = collect(
            Schema::getColumns('payments')
        )->keyBy('name');

        $provider = $columns->get(
            'payment_provider'
        );

        $this->assertIsArray($provider);

        $this->assertTrue(
            (bool) ($provider['nullable'] ?? false)
        );
    }

    public function test_payment_method_contract_uses_business_methods_not_providers(): void
    {
        $this->assertSame(
            ['cash', 'tmoney', 'flooz'],
            array_map(
                static fn (PaymentMethod $method): string => (
                    $method->value
                ),
                PaymentMethod::cases()
            )
        );

        $this->assertFalse(
            PaymentMethod::CASH->requiresProvider()
        );

        $this->assertTrue(
            PaymentMethod::TMONEY->requiresProvider()
        );

        $this->assertTrue(
            PaymentMethod::FLOOZ->requiresProvider()
        );
    }

    public function test_payment_provider_contract_is_independent_from_payment_method(): void
    {
        $this->assertSame(
            ['cashpay', 'paygate'],
            array_map(
                static fn (PaymentProvider $provider): string => (
                    $provider->value
                ),
                PaymentProvider::cases()
            )
        );
    }

    public function test_payment_model_can_persist_provider_field(): void
    {
        $payment = new Payment();

        $this->assertContains(
            'payment_provider',
            $payment->getFillable()
        );
    }

    public function test_payment_resource_exposes_method_and_provider_separately(): void
    {
        $payment = new Payment([
            'payment_method' => 'tmoney',
            'payment_provider' => 'cashpay',
            'amount' => '1500.00',
            'status' => 'pending',
            'transaction_id' => 'FOUNDATION-REFERENCE',
        ]);

        $payment->id = 123;

        $resource = (
            new PaiementResource($payment)
        )->toArray(
            Request::create(
                '/api/payments/123',
                'GET'
            )
        );

        $this->assertSame(
            'tmoney',
            $resource['moyen_paiement']
        );

        $this->assertSame(
            'cashpay',
            $resource['fournisseur_paiement']
        );
    }
}
