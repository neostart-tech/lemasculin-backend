<?php

namespace App\Payments;

enum PaymentProvider: string
{
    case CASHPAY = 'cashpay';
    case PAYGATE = 'paygate';
}
