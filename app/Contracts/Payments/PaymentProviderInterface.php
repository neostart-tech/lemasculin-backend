<?php

namespace App\Contracts\Payments;

use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentInitializationResult;

interface PaymentProviderInterface
{
    public function initialize(
        PaymentInitializationRequest $request
    ): PaymentInitializationResult;
}
