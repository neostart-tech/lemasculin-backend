<?php

namespace App\Payments;

final readonly class PaymentInitializationRequest
{
    public function __construct(
        public PaymentMethod $method,
        public int $amount,
        public string $phone,
        public ?int $providerOptionId
    ) {
    }
}
