<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reservation;
use App\Services\Notifications\BusinessNotificationOutboxWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentSettlementService
{
    public function __construct(
        private readonly BusinessNotificationOutboxWriter $outbox
    ) {
    }

    public function markPaid(Payment $payment): Payment
    {
        return $this->transition($payment, 'paid');
    }

    public function markFailed(Payment $payment): Payment
    {
        return $this->transition($payment, 'failed');
    }

    private function transition(
        Payment $payment,
        string $targetStatus
    ): Payment {
        return DB::transaction(function () use (
            $payment,
            $targetStatus
        ): Payment {
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            $target = $this->lockAndValidateTarget(
                $lockedPayment
            );

            $this->assertTransitionAllowed(
                $lockedPayment
            );

            if ($targetStatus === 'paid') {
                if ($lockedPayment->status !== 'paid') {
                    $this->assertPaymentStillPayable(
                        $lockedPayment,
                        $target
                    );
                }

                $this->applyPaidState($lockedPayment);
            } else {
                $this->applyFailedState($lockedPayment);
            }

            if ($target instanceof Reservation) {
                $this->synchronizeDepositPaidAmount(
                    $target
                );

                if ($targetStatus === 'paid') {
                    $this->outbox
                        ->recordReservationPaymentPaid(
                            $lockedPayment,
                            $target
                        );
                }
            }

            return $lockedPayment->fresh();
        }, 3);
    }

    private function assertTransitionAllowed(
        Payment $payment
    ): void {
        if ($payment->status !== 'refunded') {
            return;
        }

        throw ValidationException::withMessages([
            'payment' => (
                'Un paiement remboursé ne peut plus '
                .'changer de statut.'
            ),
            'status' => (
                'Le statut remboursé est définitif.'
            ),
        ]);
    }

    private function assertPaymentStillPayable(
        Payment $payment,
        Reservation|Order $target
    ): void {
        if ($target instanceof Reservation) {
            $this->assertReservationStillPayable(
                $payment,
                $target
            );

            return;
        }

        $this->assertOrderStillPayable(
            $payment,
            $target
        );
    }

    private function assertReservationStillPayable(
        Payment $payment,
        Reservation $reservation
    ): void {
        $amount = $this->money($payment->amount);

        if ($this->lessThanOrEqualZero($amount)) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Le montant du paiement doit être positif.'
                ),
            ]);
        }

        $paidTotal = $this->paidAmountForReservation(
            $payment,
            $reservation
        );

        $remainingTotal = $this->subtractFloorZero(
            $this->money($reservation->total_price),
            $paidTotal
        );

        if ($payment->purpose === 'deposit') {
            $this->assertDepositStillPayable(
                $payment,
                $reservation,
                $amount,
                $remainingTotal
            );

            return;
        }

        if ($payment->purpose === 'full') {
            if (!$this->equal($amount, $remainingTotal)) {
                throw ValidationException::withMessages([
                    'amount' => (
                        'Le paiement complet ne correspond '
                        .'plus au montant restant.'
                    ),
                ]);
            }

            return;
        }

        if ($payment->purpose === 'balance') {
            $this->assertBalanceStillPayable(
                $payment,
                $reservation,
                $amount,
                $remainingTotal
            );

            return;
        }

        throw ValidationException::withMessages([
            'purpose' => 'Le type de paiement est invalide.',
        ]);
    }

    private function assertDepositStillPayable(
        Payment $payment,
        Reservation $reservation,
        string $amount,
        string $remainingTotal
    ): void {
        $requiredDeposit = $this->money(
            $reservation->deposit_required_amount
        );

        if ($this->lessThanOrEqualZero($requiredDeposit)) {
            throw ValidationException::withMessages([
                'amount' => (
                    "Aucun acompte n'est requis "
                    .'pour cette réservation.'
                ),
            ]);
        }

        $paidDeposit = $this->paidAmountForReservation(
            $payment,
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
                    "Le montant dépasse l'acompte "
                    .'restant à payer.'
                ),
            ]);
        }
    }

    private function assertBalanceStillPayable(
        Payment $payment,
        Reservation $reservation,
        string $amount,
        string $remainingTotal
    ): void {
        $requiredDeposit = $this->money(
            $reservation->deposit_required_amount
        );

        $paidDeposit = $this->paidAmountForReservation(
            $payment,
            $reservation,
            'deposit'
        );

        if ($this->greaterThan(
            $requiredDeposit,
            $paidDeposit
        )) {
            throw ValidationException::withMessages([
                'purpose' => (
                    'Le solde ne peut être réglé '
                    ."qu'après paiement complet "
                    ."de l'acompte."
                ),
            ]);
        }

        if (!$this->equal($amount, $remainingTotal)) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Le paiement du solde ne correspond '
                    .'plus au montant restant.'
                ),
            ]);
        }
    }

    private function assertOrderStillPayable(
        Payment $payment,
        Order $order
    ): void {
        $amount = $this->money($payment->amount);

        if ($this->lessThanOrEqualZero($amount)) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Le montant du paiement doit être positif.'
                ),
            ]);
        }

        if (!in_array(
            $payment->purpose,
            ['full', 'balance'],
            true
        )) {
            throw ValidationException::withMessages([
                'purpose' => (
                    'Une commande accepte uniquement '
                    .'un paiement complet ou de solde.'
                ),
            ]);
        }

        $paidTotal = $this->paidAmountForOrder(
            $payment,
            $order
        );

        $remainingTotal = $this->subtractFloorZero(
            $this->money($order->total_price),
            $paidTotal
        );

        if (
            $payment->purpose === 'full'
            && !$this->equal($amount, $remainingTotal)
        ) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Le paiement complet ne correspond '
                    .'plus au montant restant.'
                ),
            ]);
        }

        if (
            $payment->purpose === 'balance'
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

    private function lockAndValidateTarget(
        Payment $payment
    ): Reservation|Order {
        $hasReservation = $payment->reservation_id !== null;
        $hasOrder = $payment->order_id !== null;

        if ($hasReservation === $hasOrder) {
            throw ValidationException::withMessages([
                'payment' => (
                    'Le paiement doit cibler exactement '
                    .'une réservation ou une commande.'
                ),
            ]);
        }

        if ($hasReservation) {
            return $this->lockAndValidateReservation(
                $payment
            );
        }

        return $this->lockAndValidateOrder($payment);
    }

    private function lockAndValidateReservation(
        Payment $payment
    ): Reservation {
        $reservation = Reservation::query()
            ->whereKey($payment->reservation_id)
            ->lockForUpdate()
            ->first();

        if (
            !$reservation
            || (int) $reservation->salon_id
                !== (int) $payment->salon_id
            || (int) $reservation->client_id
                !== (int) $payment->client_id
        ) {
            throw ValidationException::withMessages([
                'payment' => (
                    'Le paiement ne correspond pas '
                    .'à la réservation ciblée.'
                ),
            ]);
        }

        return $reservation;
    }

    private function lockAndValidateOrder(
        Payment $payment
    ): Order {
        $order = Order::query()
            ->whereKey($payment->order_id)
            ->lockForUpdate()
            ->first();

        $client = Client::query()
            ->whereKey($payment->client_id)
            ->where('salon_id', $payment->salon_id)
            ->first();

        if (
            !$order
            || !$client
            || (int) $order->salon_id
                !== (int) $payment->salon_id
            || $client->user_id === null
            || (int) $client->user_id
                !== (int) $order->user_id
        ) {
            throw ValidationException::withMessages([
                'payment' => (
                    'Le paiement ne correspond pas '
                    .'à la commande ciblée.'
                ),
            ]);
        }

        return $order;
    }

    private function applyPaidState(
        Payment $payment
    ): void {
        if ($payment->status === 'paid') {
            if ($payment->paid_at === null) {
                $payment->paid_at = now();
                $payment->save();
            }

            return;
        }

        $payment->status = 'paid';
        $payment->paid_at = now();
        $payment->save();
    }

    private function applyFailedState(
        Payment $payment
    ): void {
        if (
            $payment->status === 'failed'
            && $payment->paid_at === null
        ) {
            return;
        }

        $payment->status = 'failed';
        $payment->paid_at = null;
        $payment->save();
    }

    private function paidAmountForReservation(
        Payment $payment,
        Reservation $reservation,
        ?string $purpose = null
    ): string {
        $query = Payment::query()
            ->where('salon_id', $reservation->salon_id)
            ->where('reservation_id', $reservation->id)
            ->where('status', 'paid')
            ->where(
                'id',
                '!=',
                $payment->getKey()
            );

        if ($purpose !== null) {
            $query->where('purpose', $purpose);
        }

        return $this->money($query->sum('amount'));
    }

    private function paidAmountForOrder(
        Payment $payment,
        Order $order
    ): string {
        return $this->money(
            Payment::query()
                ->where('salon_id', $order->salon_id)
                ->where('order_id', $order->id)
                ->where('status', 'paid')
                ->where(
                    'id',
                    '!=',
                    $payment->getKey()
                )
                ->sum('amount')
        );
    }

    private function synchronizeDepositPaidAmount(
        Reservation $reservation
    ): void {
        $paidDeposit = $this->money(
            Payment::query()
                ->where(
                    'salon_id',
                    $reservation->salon_id
                )
                ->where(
                    'reservation_id',
                    $reservation->id
                )
                ->where('purpose', 'deposit')
                ->where('status', 'paid')
                ->sum('amount')
        );

        $requiredDeposit = $this->money(
            $reservation->deposit_required_amount
        );

        $synchronizedAmount = $this->greaterThan(
            $paidDeposit,
            $requiredDeposit
        )
            ? $requiredDeposit
            : $paidDeposit;

        if ($this->equal(
            $this->money(
                $reservation->deposit_paid_amount
            ),
            $synchronizedAmount
        )) {
            return;
        }

        $reservation->deposit_paid_amount =
            $synchronizedAmount;

        $reservation->save();
    }

    private function money(
        string|int|float|null $amount
    ): string {
        return bcadd(
            (string) ($amount ?? 0),
            '0',
            2
        );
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
