<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentProviderInterface;
use App\Payments\PaymentProvider;
use App\Payments\UnsupportedPaymentProviderException;

final class PaymentProviderResolver
{
    public function __construct(
        private readonly CashPayPaymentProvider $cashPayProvider
    ) {
    }

    public function resolve(
        PaymentProvider $provider
    ): PaymentProviderInterface {
        return match ($provider) {
            PaymentProvider::CASHPAY => $this->cashPayProvider,
            PaymentProvider::PAYGATE => throw new UnsupportedPaymentProviderException(
                $provider
            ),
        };
    }

    /**
     * @return list<PaymentProvider>
     */
    public function supportedProviders(): array
    {
        return [
            PaymentProvider::CASHPAY,
        ];
    }
}
