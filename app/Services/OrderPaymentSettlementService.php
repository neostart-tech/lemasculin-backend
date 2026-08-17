<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\StockItem;
use App\Services\Notifications\BusinessNotificationOutboxWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderPaymentSettlementService
{
    public function __construct(
        private readonly BusinessNotificationOutboxWriter $outbox
    ) {
    }

    /**
     * @return array{
     *     payment: Payment,
     *     order: Order,
     *     newly_settled: bool,
     *     stock_alerts: array<int, array{
     *         level: string,
     *         item: StockItem
     *     }>
     * }
     */
    public function markPaid(Payment $payment): array
    {
        return DB::transaction(function () use (
            $payment
        ): array {
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            $order = $this->lockAndValidateOrder(
                $lockedPayment
            );

            $this->assertTransitionAllowed(
                $lockedPayment
            );

            if ($lockedPayment->status === 'paid') {
                return [
                    'payment' => $lockedPayment->fresh(),
                    'order' => $order->fresh(),
                    'newly_settled' => false,
                    'stock_alerts' => [],
                ];
            }

            $this->assertPaymentStillPayable(
                $lockedPayment,
                $order
            );

            $stockAlerts = $this->consumeStock(
                $lockedPayment,
                $order
            );

            $lockedPayment->status = 'paid';
            $lockedPayment->paid_at = now();
            $lockedPayment->save();

            $order->status = 'paid';
            $order->save();

            $this->outbox->recordOrderPaid(
                $lockedPayment,
                $order
            );

            return [
                'payment' => $lockedPayment->fresh(),
                'order' => $order->fresh(),
                'newly_settled' => true,
                'stock_alerts' => $stockAlerts,
            ];
        }, 3);
    }

    private function lockAndValidateOrder(
        Payment $payment
    ): Order {
        if (
            $payment->order_id === null
            || $payment->reservation_id !== null
        ) {
            throw ValidationException::withMessages([
                'payment' => (
                    'Le paiement doit cibler uniquement '
                    .'une commande.'
                ),
            ]);
        }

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

        $paidTotal = $this->money(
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

    /**
     * @return array<int, array{
     *     level: string,
     *     item: StockItem
     * }>
     */
    private function consumeStock(
        Payment $payment,
        Order $order
    ): array {
        $items = OrderItem::query()
            ->where('order_id', $order->id)
            ->orderBy('stock_item_id')
            ->lockForUpdate()
            ->get();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'stock' => (
                    'La commande ne contient aucun article.'
                ),
            ]);
        }

        $requirements = [];

        foreach ($items as $item) {
            $stockItemId = (int) $item->stock_item_id;
            $quantity = (int) $item->quantity;

            if ($quantity <= 0) {
                throw ValidationException::withMessages([
                    'stock' => (
                        'La quantité commandée est invalide.'
                    ),
                ]);
            }

            $requirements[$stockItemId] = (
                $requirements[$stockItemId] ?? 0
            ) + $quantity;
        }

        ksort($requirements);

        $stocks = StockItem::query()
            ->whereIn('id', array_keys($requirements))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($stocks->count() !== count($requirements)) {
            throw ValidationException::withMessages([
                'stock' => (
                    'Un article de la commande est introuvable.'
                ),
            ]);
        }

        foreach ($requirements as $stockItemId => $quantity) {
            $stock = $stocks->get($stockItemId);

            if (
                !$stock
                || (int) $stock->salon_id
                    !== (int) $payment->salon_id
                || (int) $stock->salon_id
                    !== (int) $order->salon_id
            ) {
                throw ValidationException::withMessages([
                    'stock' => (
                        'Un article de la commande '
                        .'appartient à un autre salon.'
                    ),
                ]);
            }

            if ((int) $stock->current_stock < $quantity) {
                throw ValidationException::withMessages([
                    'stock' => (
                        "Stock insuffisant pour l'article "
                        .$stock->name.'.'
                    ),
                ]);
            }
        }

        $alerts = [];

        foreach ($requirements as $stockItemId => $quantity) {
            $stock = $stocks->get($stockItemId);
            $stock->current_stock = (
                (int) $stock->current_stock
                - $quantity
            );
            $stock->save();

            if ((int) $stock->current_stock === 0) {
                $alerts[] = [
                    'level' => 'empty',
                    'item' => $stock->fresh(),
                ];

                continue;
            }

            if (
                (int) $stock->current_stock
                <= (int) $stock->min_stock
            ) {
                $alerts[] = [
                    'level' => 'low',
                    'item' => $stock->fresh(),
                ];
            }
        }

        return $alerts;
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
