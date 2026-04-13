<?php

namespace App\Observers;

use App\Models\Payment;
use App\Models\Reservation;

class PaymentObserver
{
    /**
     * Handle the Payment "created" event.
     */
    public function created(Payment $payment): void
    {
        if ($payment->status === 'paid' && $payment->reservation_id) {
            $reservation = Reservation::find($payment->reservation_id);
            if ($reservation && $reservation->status === 'pending') {
                $reservation->update(['status' => 'confirmed']);
            }
        }
    }
}
