<?php

namespace App\Payments;

/** Notification authentique d'un prestataire. status : succeeded | failed. amount : FCFA si fourni. */
final class PaymentEvent
{
    public function __construct(
        public readonly string $reference,
        public readonly string $status,
        public readonly array $payload = [],
        public readonly ?int $amount = null,
    ) {}
}
