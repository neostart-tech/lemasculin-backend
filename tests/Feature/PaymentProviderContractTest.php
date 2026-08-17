<?php

namespace Tests\Feature;

use App\Http\Controllers\commandes\CommandeController;
use App\Payments\PaymentMethod;
use App\Services\CashPayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class PaymentProviderContractTest extends TestCase
{
    use RefreshDatabase;

    private const CONTRACT = (
        'App\\Contracts\\Payments\\PaymentProviderInterface'
    );

    private const REQUEST = (
        'App\\Payments\\PaymentInitializationRequest'
    );

    private const RESULT = (
        'App\\Payments\\PaymentInitializationResult'
    );

    private const CASHPAY_ADAPTER = (
        'App\\Services\\Payments\\CashPayPaymentProvider'
    );

    public function test_provider_contract_and_value_objects_exist(): void
    {
        $this->assertTrue(
            interface_exists(self::CONTRACT)
        );

        $this->assertTrue(
            class_exists(self::REQUEST)
        );

        $this->assertTrue(
            class_exists(self::RESULT)
        );

        $this->assertTrue(
            class_exists(self::CASHPAY_ADAPTER)
        );
    }

    public function test_initialization_request_snapshots_provider_neutral_inputs(): void
    {
        $this->assertTrue(
            class_exists(self::REQUEST)
        );

        $requestClass = self::REQUEST;

        $request = new $requestClass(
            method: PaymentMethod::TMONEY,
            amount: 1500,
            phone: '+22890123456',
            providerOptionId: 7
        );

        $this->assertSame(
            PaymentMethod::TMONEY,
            $request->method
        );
        $this->assertSame(1500, $request->amount);
        $this->assertSame(
            '+22890123456',
            $request->phone
        );
        $this->assertSame(
            7,
            $request->providerOptionId
        );
    }

    public function test_initialization_request_allows_provider_option_to_be_absent(): void
    {
        $this->assertTrue(
            class_exists(self::REQUEST)
        );

        $requestClass = self::REQUEST;

        $request = new $requestClass(
            method: PaymentMethod::FLOOZ,
            amount: 2000,
            phone: '+22890123456',
            providerOptionId: null
        );

        $this->assertSame(
            PaymentMethod::FLOOZ,
            $request->method
        );

        $this->assertNull(
            $request->providerOptionId
        );
    }

    public function test_initialization_result_normalizes_reference_and_payment_url(): void
    {
        $this->assertTrue(
            class_exists(self::RESULT)
        );

        $resultClass = self::RESULT;

        $result = new $resultClass(
            reference: 'CP-ORDER-123',
            paymentUrl: 'https://cashpay.example.test/pay/123'
        );

        $this->assertSame(
            'CP-ORDER-123',
            $result->reference
        );

        $this->assertSame(
            'https://cashpay.example.test/pay/123',
            $result->paymentUrl
        );
    }

    public function test_initialization_result_rejects_empty_reference_or_url(): void
    {
        $this->assertTrue(
            class_exists(self::RESULT)
        );

        $resultClass = self::RESULT;

        foreach ([
            ['', 'https://cashpay.example.test/pay/123'],
            ['CP-ORDER-123', ''],
            ['   ', 'https://cashpay.example.test/pay/123'],
            ['CP-ORDER-123', '   '],
        ] as [$reference, $paymentUrl]) {
            try {
                new $resultClass(
                    reference: $reference,
                    paymentUrl: $paymentUrl
                );

                $this->fail(
                    'Invalid provider result should be rejected.'
                );
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_cashpay_adapter_implements_generic_provider_contract(): void
    {
        $this->assertTrue(
            interface_exists(self::CONTRACT)
        );

        $this->assertTrue(
            class_exists(self::CASHPAY_ADAPTER)
        );

        $this->assertTrue(
            is_a(
                self::CASHPAY_ADAPTER,
                self::CONTRACT,
                true
            )
        );
    }

    public function test_cashpay_adapter_translates_legacy_service_response(): void
    {
        $this->assertTrue(
            class_exists(self::REQUEST)
        );

        $this->assertTrue(
            class_exists(self::CASHPAY_ADAPTER)
        );

        $cashPay = Mockery::mock(
            CashPayService::class
        );

        $cashPay->shouldReceive('createOrder')
            ->once()
            ->with(
                1500,
                '+22890123456',
                7
            )
            ->andReturn([
                'order_reference' => 'CP-ORDER-123',
                'bill_url' => (
                    'https://cashpay.example.test/pay/123'
                ),
            ]);

        $adapterClass = self::CASHPAY_ADAPTER;
        $requestClass = self::REQUEST;

        $adapter = new $adapterClass($cashPay);

        $result = $adapter->initialize(
            new $requestClass(
                method: PaymentMethod::TMONEY,
                amount: 1500,
                phone: '+22890123456',
                providerOptionId: 7
            )
        );

        $this->assertSame(
            'CP-ORDER-123',
            $result->reference
        );

        $this->assertSame(
            'https://cashpay.example.test/pay/123',
            $result->paymentUrl
        );
    }

    public function test_order_controller_depends_on_provider_resolver_without_global_provider_binding(): void
    {
        $resolverClass = (
            'App\\Services\\Payments\\PaymentProviderResolver'
        );

        $this->assertTrue(
            class_exists($resolverClass)
        );

        $this->assertFalse(
            app()->bound(self::CONTRACT)
        );

        $resolver = app($resolverClass);

        $this->assertInstanceOf(
            $resolverClass,
            $resolver
        );

        $constructor = new ReflectionMethod(
            CommandeController::class,
            '__construct'
        );

        $parameters = $constructor->getParameters();

        $this->assertNotEmpty($parameters);

        $type = $parameters[0]->getType();

        $this->assertNotNull($type);

        $this->assertSame(
            $resolverClass,
            $type->getName()
        );

        $controller = app(
            CommandeController::class
        );

        $this->assertInstanceOf(
            CommandeController::class,
            $controller
        );
    }

}
