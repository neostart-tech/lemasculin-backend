<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentProviderInterface;
use App\Payments\InvalidPaymentProviderResponseException;
use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentInitializationResult;
use App\Services\CashPayService;
use InvalidArgumentException;

final class CashPayPaymentProvider implements PaymentProviderInterface
{
    public function __construct(
        private readonly CashPayService $cashPayService
    ) {
    }

    public function initialize(
        PaymentInitializationRequest $request
    ): PaymentInitializationResult {
        $response = $this->cashPayService->createOrder(
            $request->amount,
            $request->phone,
            $request->providerOptionId
        );

        if (!is_array($response)) {
            throw new InvalidPaymentProviderResponseException(
                'CashPay returned an invalid response.'
            );
        }

        $reference = $response['order_reference'] ?? null;
        $paymentUrl = $response['bill_url'] ?? null;

        if (
            !is_string($reference)
            || !is_string($paymentUrl)
        ) {
            throw new InvalidPaymentProviderResponseException(
                'CashPay returned an invalid response.'
            );
        }

        try {
            return new PaymentInitializationResult(
                reference: $reference,
                paymentUrl: $paymentUrl
            );
        } catch (InvalidArgumentException $exception) {
            throw new InvalidPaymentProviderResponseException(
                'CashPay returned an invalid response.',
                previous: $exception
            );
        }
    }
}
