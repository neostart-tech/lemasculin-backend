<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Salon;
use App\Payments\PaymentMethod;
use App\Payments\PaymentProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function processPayment(
        Salon $salon,
        array $data
    ): Payment {
        [
            'method' => $paymentMethod,
            'provider' => $paymentProvider,
        ] = $this->validatePaymentChannel($data);

        return DB::transaction(function () use (
            $salon,
            $data,
            $paymentMethod,
            $paymentProvider
        ): Payment {
            $hasReservation = !empty(
                $data['reservation_id'] ?? null
            );

            $hasOrder = !empty(
                $data['order_id'] ?? null
            );

            if ($hasReservation === $hasOrder) {
                $field = $hasOrder
                    ? 'order_id'
                    : 'reservation_id';

                throw ValidationException::withMessages([
                    $field => (
                        'Le paiement doit cibler exactement '
                        .'une réservation ou une commande.'
                    ),
                ]);
            }

            $client = Client::query()
                ->where('salon_id', $salon->id)
                ->findOrFail($data['client_id']);

            $reservation = null;
            $order = null;
            $purpose = $data['purpose'] ?? 'full';
            $amount = $this->money($data['amount']);

            if ($hasReservation) {
                $reservation = Reservation::query()
                    ->where('salon_id', $salon->id)
                    ->lockForUpdate()
                    ->findOrFail($data['reservation_id']);

                $this->assertReservationPayment(
                    $salon,
                    $reservation,
                    $client,
                    $purpose,
                    $amount
                );
            }

            if ($hasOrder) {
                $order = Order::query()
                    ->where('salon_id', $salon->id)
                    ->lockForUpdate()
                    ->findOrFail($data['order_id']);

                $this->assertOrderPayment(
                    $salon,
                    $order,
                    $client,
                    $purpose,
                    $amount
                );
            }

            return Payment::query()->create([
                'salon_id' => $salon->id,
                'client_id' => $client->id,
                'reservation_id' => $reservation?->id,
                'order_id' => $order?->id,
                'amount' => $amount,
                'purpose' => $purpose,
                'payment_method' => $paymentMethod->value,
                'payment_provider' => $paymentProvider?->value,
                'status' => 'pending',
                'paid_at' => null,
                'transaction_id' => (
                    $data['transaction_id'] ?? null
                ),
                'details' => $data['details'] ?? [],
            ]);
        }, 3);
    }

    /**
     * @return array{
     *     method: PaymentMethod,
     *     provider: ?PaymentProvider
     * }
     */
    private function validatePaymentChannel(
        array $data
    ): array {
        $methodValue = $data['payment_method'] ?? null;

        if (!is_string($methodValue)) {
            throw ValidationException::withMessages([
                'payment_method' => (
                    'Le moyen de paiement est invalide.'
                ),
            ]);
        }

        $method = PaymentMethod::tryFrom($methodValue);

        if ($method === null) {
            throw ValidationException::withMessages([
                'payment_method' => (
                    'Le moyen de paiement est invalide.'
                ),
            ]);
        }

        $providerValue = $data['payment_provider'] ?? null;
        $provider = null;

        if ($providerValue !== null) {
            if (!is_string($providerValue)) {
                throw ValidationException::withMessages([
                    'payment_provider' => (
                        'Le fournisseur de paiement est invalide.'
                    ),
                ]);
            }

            $provider = PaymentProvider::tryFrom(
                $providerValue
            );

            if ($provider === null) {
                throw ValidationException::withMessages([
                    'payment_provider' => (
                        'Le fournisseur de paiement est invalide.'
                    ),
                ]);
            }
        }

        if ($method->requiresProvider() && $provider === null) {
            throw ValidationException::withMessages([
                'payment_provider' => (
                    'Un fournisseur de paiement est requis '
                    .'pour ce moyen de paiement.'
                ),
            ]);
        }

        if (!$method->requiresProvider() && $provider !== null) {
            throw ValidationException::withMessages([
                'payment_provider' => (
                    'Ce moyen de paiement ne doit pas '
                    .'utiliser de fournisseur externe.'
                ),
            ]);
        }

        return [
            'method' => $method,
            'provider' => $provider,
        ];
    }

    private function assertReservationPayment(
        Salon $salon,
        Reservation $reservation,
        Client $client,
        string $purpose,
        string $amount
    ): void {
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

        $paidTotal = $this->paidAmountForReservation(
            $salon,
            $reservation
        );

        $remainingTotal = $this->subtractFloorZero(
            $this->money($reservation->total_price),
            $paidTotal
        );

        if ($purpose === 'deposit') {
            $requiredDeposit = $this->money(
                $reservation->deposit_required_amount
            );

            if ($this->lessThanOrEqualZero($requiredDeposit)) {
                throw ValidationException::withMessages([
                    'amount' => (
                        'Aucun acompte n’est requis '
                        .'pour cette réservation.'
                    ),
                ]);
            }

            $paidDeposit = $this->paidAmountForReservation(
                $salon,
                $reservation,
                'deposit'
            );

            $remainingDeposit = $this->subtractFloorZero(
                $requiredDeposit,
                $paidDeposit
            );

            if (
                $this->greaterThan($amount, $remainingDeposit)
                || $this->greaterThan($amount, $remainingTotal)
            ) {
                throw ValidationException::withMessages([
                    'amount' => (
                        'Le montant dépasse l’acompte '
                        .'restant à payer.'
                    ),
                ]);
            }

            return;
        }

        if ($purpose === 'full') {
            if (!$this->equal($amount, $remainingTotal)) {
                throw ValidationException::withMessages([
                    'amount' => (
                        'Un paiement complet doit correspondre '
                        .'exactement au montant restant.'
                    ),
                ]);
            }

            return;
        }

        if ($purpose === 'balance') {
            $requiredDeposit = $this->money(
                $reservation->deposit_required_amount
            );

            $paidDeposit = $this->paidAmountForReservation(
                $salon,
                $reservation,
                'deposit'
            );

            if (
                $this->greaterThan(
                    $requiredDeposit,
                    $paidDeposit
                )
            ) {
                throw ValidationException::withMessages([
                    'purpose' => (
                        'Le solde ne peut être réglé '
                        .'qu’après paiement complet '
                        .'de l’acompte.'
                    ),
                ]);
            }

            if (!$this->equal($amount, $remainingTotal)) {
                throw ValidationException::withMessages([
                    'amount' => (
                        'Le paiement du solde doit correspondre '
                        .'exactement au montant restant.'
                    ),
                ]);
            }

            return;
        }

        throw ValidationException::withMessages([
            'purpose' => 'Le type de paiement est invalide.',
        ]);
    }

    private function assertOrderPayment(
        Salon $salon,
        Order $order,
        Client $client,
        string $purpose,
        string $amount
    ): void {
        if (
            $client->user_id === null
            || (int) $client->user_id
                !== (int) $order->user_id
        ) {
            throw ValidationException::withMessages([
                'client_id' => (
                    'Le client ne correspond pas '
                    .'au propriétaire de la commande.'
                ),
            ]);
        }

        if (!in_array($purpose, ['full', 'balance'], true)) {
            throw ValidationException::withMessages([
                'purpose' => (
                    'Une commande accepte uniquement '
                    .'un paiement complet ou de solde.'
                ),
            ]);
        }

        $paidTotal = $this->paidAmountForOrder(
            $salon,
            $order
        );

        $remainingTotal = $this->subtractFloorZero(
            $this->money($order->total_price),
            $paidTotal
        );

        if (
            $purpose === 'full'
            && !$this->equal($amount, $remainingTotal)
        ) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Un paiement complet doit correspondre '
                    .'exactement au montant restant.'
                ),
            ]);
        }

        if (
            $purpose === 'balance'
            && $this->greaterThan($amount, $remainingTotal)
        ) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Le montant dépasse le solde '
                    .'restant à payer.'
                ),
            ]);
        }
    }

    private function paidAmountForReservation(
        Salon $salon,
        Reservation $reservation,
        ?string $purpose = null
    ): string {
        $query = Payment::query()
            ->where('salon_id', $salon->id)
            ->where('reservation_id', $reservation->id)
            ->where('status', 'paid');

        if ($purpose !== null) {
            $query->where('purpose', $purpose);
        }

        return $this->money($query->sum('amount'));
    }

    private function paidAmountForOrder(
        Salon $salon,
        Order $order
    ): string {
        return $this->money(
            Payment::query()
                ->where('salon_id', $salon->id)
                ->where('order_id', $order->id)
                ->where('status', 'paid')
                ->sum('amount')
        );
    }

    private function money(
        string|int|float|null $amount
    ): string {
        return bcadd((string) ($amount ?? 0), '0', 2);
    }

    private function subtractFloorZero(
        string $left,
        string $right
    ): string {
        $result = bcsub($left, $right, 2);

        return bccomp($result, '0', 2) < 0
            ? '0.00'
            : $result;
    }

    private function greaterThan(
        string $left,
        string $right
    ): bool {
        return bccomp($left, $right, 2) > 0;
    }

    private function equal(
        string $left,
        string $right
    ): bool {
        return bccomp($left, $right, 2) === 0;
    }

    private function lessThanOrEqualZero(
        string $amount
    ): bool {
        return bccomp($amount, '0', 2) <= 0;
    }
}
