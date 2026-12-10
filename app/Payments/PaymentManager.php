<?php

namespace App\Payments;

use InvalidArgumentException;

/** Choisit le prestataire d'après config('payments.driver') (variable PAYMENT_DRIVER). */
class PaymentManager
{
    public function driver(?string $name = null): PaymentProvider
    {
        $name ??= config('payments.driver', 'fake');
        $class = config("payments.drivers.$name");
        if (! $class) {
            throw new InvalidArgumentException("Prestataire de paiement inconnu : {$name}");
        }

        return app($class);
    }

    public function has(string $name): bool
    {
        return (bool) config("payments.drivers.$name");
    }
}
