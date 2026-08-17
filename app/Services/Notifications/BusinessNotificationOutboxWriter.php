<?php

namespace App\Services\Notifications;

use App\Models\Client;
use App\Models\NotificationOutbox;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BusinessNotificationOutboxWriter
{
    public function recordReservationPaymentPaid(
        Payment $payment,
        Reservation $reservation
    ): void {
        foreach (
            $this->customerDestinations($payment)
            as $destination
        ) {
            $channel = $destination['channel'];

            $this->insertOnce([
                'salon_id' => (int) $payment->salon_id,
                'event_type' => 'payment.received',
                'aggregate_type' => 'payment',
                'aggregate_id' => (string) $payment->id,
                'recipient_type' => $destination['recipient_type'],
                'recipient_id' => $destination['recipient_id'],
                'channel' => $channel,
                'destination' => $destination['destination'],
                'payload' => [
                    'payment_id' => (string) $payment->id,
                    'reservation_id' => (string) $reservation->id,
                    'amount' => (string) $payment->amount,
                    'purpose' => (string) $payment->purpose,
                    'paid_at' => $payment->paid_at?->toISOString(),
                ],
                'deduplication_key' => (
                    "payment:{$payment->id}:customer:{$channel}"
                ),
            ]);
        }
    }

    public function recordOrderPaid(
        Payment $payment,
        Order $order
    ): void {
        foreach (
            $this->customerDestinations($payment)
            as $destination
        ) {
            $channel = $destination['channel'];

            $this->insertOnce([
                'salon_id' => (int) $payment->salon_id,
                'event_type' => 'order.paid',
                'aggregate_type' => 'order',
                'aggregate_id' => (string) $order->id,
                'recipient_type' => $destination['recipient_type'],
                'recipient_id' => $destination['recipient_id'],
                'channel' => $channel,
                'destination' => $destination['destination'],
                'payload' => [
                    'order_id' => (string) $order->id,
                    'payment_id' => (string) $payment->id,
                    'reference' => (string) $order->reference,
                    'total_price' => (string) $order->total_price,
                    'paid_at' => $payment->paid_at?->toISOString(),
                ],
                'deduplication_key' => (
                    "order:{$order->id}:customer:{$channel}"
                ),
            ]);
        }
    }

    /**
     * @return array<int, array{
     *     channel: string,
     *     destination: string,
     *     recipient_type: string,
     *     recipient_id: string
     * }>
     */
    private function customerDestinations(
        Payment $payment
    ): array {
        $client = Client::query()
            ->whereKey($payment->client_id)
            ->where('salon_id', $payment->salon_id)
            ->first();

        if (!$client) {
            return [];
        }

        $user = null;

        if ($client->user_id !== null) {
            $user = User::query()
                ->whereKey($client->user_id)
                ->where('salon_id', $payment->salon_id)
                ->first();
        }

        $destinations = [];

        $email = $this->emailDestination(
            $user,
            $client
        );

        if ($email !== null) {
            $destinations[] = $email;
        }

        $whatsapp = $this->whatsAppDestination(
            $user,
            $client
        );

        if ($whatsapp !== null) {
            $destinations[] = $whatsapp;
        }

        return $destinations;
    }

    /**
     * @return array{
     *     channel: string,
     *     destination: string,
     *     recipient_type: string,
     *     recipient_id: string
     * }|null
     */
    private function emailDestination(
        ?User $user,
        Client $client
    ): ?array {
        $userEmail = $this->validEmail(
            $user?->email_normalized
        );

        if ($user !== null && $userEmail !== null) {
            return [
                'channel' => 'email',
                'destination' => $userEmail,
                'recipient_type' => 'user',
                'recipient_id' => (string) $user->id,
            ];
        }

        $clientEmail = $this->validEmail(
            $client->email_normalized
                ?: $client->email
        );

        if ($clientEmail === null) {
            return null;
        }

        return [
            'channel' => 'email',
            'destination' => $clientEmail,
            'recipient_type' => 'client',
            'recipient_id' => (string) $client->id,
        ];
    }

    /**
     * @return array{
     *     channel: string,
     *     destination: string,
     *     recipient_type: string,
     *     recipient_id: string
     * }|null
     */
    private function whatsAppDestination(
        ?User $user,
        Client $client
    ): ?array {
        $userPhone = $this->normalizedPhone(
            $user?->phone_normalized
        );

        if ($user !== null && $userPhone !== null) {
            return [
                'channel' => 'whatsapp',
                'destination' => $userPhone,
                'recipient_type' => 'user',
                'recipient_id' => (string) $user->id,
            ];
        }

        $clientPhone = $this->normalizedPhone(
            $client->phone_normalized
        );

        if ($clientPhone === null) {
            return null;
        }

        return [
            'channel' => 'whatsapp',
            'destination' => $clientPhone,
            'recipient_type' => 'client',
            'recipient_id' => (string) $client->id,
        ];
    }

    private function validEmail(
        mixed $email
    ): ?string {
        if (!is_string($email)) {
            return null;
        }

        $normalized = mb_strtolower(
            trim($email)
        );

        if (
            $normalized === ''
            || filter_var(
                $normalized,
                FILTER_VALIDATE_EMAIL
            ) === false
        ) {
            return null;
        }

        return $normalized;
    }

    private function normalizedPhone(
        mixed $phone
    ): ?string {
        if (!is_string($phone)) {
            return null;
        }

        $normalized = trim($phone);

        if (
            $normalized === ''
            || !preg_match(
                '/^\+[1-9][0-9]{7,14}$/',
                $normalized
            )
        ) {
            return null;
        }

        return $normalized;
    }

    /**
     * @param array{
     *     salon_id: int,
     *     event_type: string,
     *     aggregate_type: string,
     *     aggregate_id: string,
     *     recipient_type: string,
     *     recipient_id: string,
     *     channel: string,
     *     destination: string,
     *     payload: array<string, mixed>,
     *     deduplication_key: string
     * } $data
     */
    private function insertOnce(
        array $data
    ): void {
        $now = now();

        DB::table(
            (new NotificationOutbox())->getTable()
        )->insertOrIgnore([
            'salon_id' => $data['salon_id'],
            'event_type' => $data['event_type'],
            'aggregate_type' => $data['aggregate_type'],
            'aggregate_id' => $data['aggregate_id'],
            'recipient_type' => $data['recipient_type'],
            'recipient_id' => $data['recipient_id'],
            'channel' => $data['channel'],
            'destination' => $data['destination'],
            'payload' => json_encode(
                $data['payload'],
                JSON_THROW_ON_ERROR
            ),
            'deduplication_key' => (
                $data['deduplication_key']
            ),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
