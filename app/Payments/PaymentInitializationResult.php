<?php

namespace App\Payments;

use InvalidArgumentException;

final readonly class PaymentInitializationResult
{
    public function __construct(
        public string $reference,
        public string $paymentUrl
    ) {
        if (trim($reference) === '') {
            throw new InvalidArgumentException(
                'Payment provider reference cannot be empty.'
            );
        }

        if (trim($paymentUrl) === '') {
            throw new InvalidArgumentException(
                'Payment provider URL cannot be empty.'
            );
        }
    }
}
