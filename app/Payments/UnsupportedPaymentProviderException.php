<?php

namespace App\Payments;

use RuntimeException;

final class UnsupportedPaymentProviderException extends RuntimeException
{
    public function __construct(
        public readonly PaymentProvider $provider
    ) {
        parent::__construct(
            'Payment provider is not supported: '
            .$provider->value
        );
    }
}
