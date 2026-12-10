<?php

namespace App\Payments;

/** Résultat d'initiate(). `immediate` : statut déjà connu (succeeded|failed), utilisé par le faux prestataire. */
final class PaymentInit
{
    public function __construct(
        public readonly string $reference,
        public readonly ?string $paymentUrl,
        public readonly ?string $immediate = null,
    ) {}
}
