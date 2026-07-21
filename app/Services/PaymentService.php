<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Reservation;

class PaymentService
{
    /**
     * Process a local or external payment.
     */
    public function processPayment($data)
    {
        // Integration with Stripe or FedaPay would go here
        $payment = Payment::create([
            'salon_id' => $reservation->salon_id,
            'client_id' => $data['client_id'],
            'reservation_id' => $data['reservation_id'] ?? null,
            'amount' => $data['amount'],
            'payment_method' => $data['payment_method'],
            'status' => 'paid', // Assuming success for now
            'transaction_id' => $data['transaction_id'] ?? null,
            'details' => $data['details'] ?? [],
        ]);

        return $payment;
    }
}
