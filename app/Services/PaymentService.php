<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Salon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function processPayment(
        Salon $salon,
        array $data
    ): Payment {
        return DB::transaction(function () use (
            $salon,
            $data
        ): Payment {
            $client = Client::query()
                ->where('salon_id', $salon->id)
                ->findOrFail($data['client_id']);

            $reservation = null;

            if (!empty($data['reservation_id'])) {
                $reservation = Reservation::query()
                    ->where('salon_id', $salon->id)
                    ->lockForUpdate()
                    ->findOrFail($data['reservation_id']);

                if (
                    (int) $reservation->client_id
                    !== (int) $client->id
                ) {
                    throw ValidationException::withMessages([
                        'client_id' => (
                            'Le client ne correspond pas '
                            .'à la réservation.'
                        ),
                    ]);
                }
            }

            if (!empty($data['order_id'])) {
                Order::query()
                    ->where('salon_id', $salon->id)
                    ->findOrFail($data['order_id']);
            }

            $status = $data['status'] ?? 'paid';

            return Payment::query()->create([
                'salon_id' => $salon->id,
                'client_id' => $client->id,
                'reservation_id' => $reservation?->id,
                'order_id' => $data['order_id'] ?? null,
                'amount' => $data['amount'],
                'purpose' => $data['purpose'] ?? 'full',
                'payment_method' => $data['payment_method'],
                'status' => $status,
                'paid_at' => $status === 'paid' ? now() : null,
                'transaction_id' => (
                    $data['transaction_id'] ?? null
                ),
                'details' => $data['details'] ?? [],
            ]);
        });
    }
}
