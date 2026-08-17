<?php

namespace App\Payments;

enum PaymentMethod: string
{
    case CASH = 'cash';
    case TMONEY = 'tmoney';
    case FLOOZ = 'flooz';

    public function requiresProvider(): bool
    {
        return match ($this) {
            self::CASH => false,
            self::TMONEY,
            self::FLOOZ => true,
        };
    }
}
