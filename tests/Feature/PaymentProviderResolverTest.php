<?php

namespace Tests\Feature;

use App\Contracts\Payments\PaymentProviderInterface;
use App\Payments\PaymentProvider;
use App\Services\Payments\CashPayPaymentProvider;
use Tests\TestCase;

class PaymentProviderResolverTest extends TestCase
{
    private const RESOLVER = (
        'App\\Services\\Payments\\PaymentProviderResolver'
    );

    private const UNSUPPORTED = (
        'App\\Payments\\UnsupportedPaymentProviderException'
    );

    public function test_resolver_and_typed_exception_exist(): void
    {
        $this->assertTrue(
            class_exists(self::RESOLVER)
        );

        $this->assertTrue(
            class_exists(self::UNSUPPORTED)
        );
    }

    public function test_cashpay_resolves_to_existing_adapter(): void
    {
        $this->assertTrue(
            class_exists(self::RESOLVER)
        );

        $resolverClass = self::RESOLVER;
        $resolver = app($resolverClass);

        $resolved = $resolver->resolve(
            PaymentProvider::CASHPAY
        );

        $this->assertInstanceOf(
            PaymentProviderInterface::class,
            $resolved
        );

        $this->assertInstanceOf(
            CashPayPaymentProvider::class,
            $resolved
        );
    }

    public function test_paygate_is_explicitly_unsupported_until_adapter_exists(): void
    {
        $this->assertTrue(
            class_exists(self::RESOLVER)
        );

        $this->assertTrue(
            class_exists(self::UNSUPPORTED)
        );

        $resolverClass = self::RESOLVER;
        $exceptionClass = self::UNSUPPORTED;

        $resolver = app($resolverClass);

        try {
            $resolver->resolve(
                PaymentProvider::PAYGATE
            );

            $this->fail(
                'PayGate must remain unsupported until its adapter exists.'
            );
        } catch (\Throwable $exception) {
            $this->assertInstanceOf(
                $exceptionClass,
                $exception
            );
        }
    }

    public function test_supported_providers_are_explicit_and_provider_typed(): void
    {
        $this->assertTrue(
            class_exists(self::RESOLVER)
        );

        $resolverClass = self::RESOLVER;
        $resolver = app($resolverClass);

        $providers = $resolver->supportedProviders();

        $this->assertSame(
            [
                PaymentProvider::CASHPAY,
            ],
            $providers
        );

        foreach ($providers as $provider) {
            $this->assertInstanceOf(
                PaymentProvider::class,
                $provider
            );
        }
    }

    public function test_resolving_same_provider_is_stable_within_container(): void
    {
        $this->assertTrue(
            class_exists(self::RESOLVER)
        );

        $resolverClass = self::RESOLVER;
        $resolver = app($resolverClass);

        $first = $resolver->resolve(
            PaymentProvider::CASHPAY
        );

        $second = $resolver->resolve(
            PaymentProvider::CASHPAY
        );

        $this->assertSame(
            $first,
            $second
        );
    }
}
