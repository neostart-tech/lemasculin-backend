<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\StockItem;
use App\Models\User;
use App\Payments\PaymentMethod;
use App\Payments\PaymentProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderCreationService
{
    /**
     * @param array<int, array{
     *     article_id: int,
     *     quantite: int
     * }> $articles
     *
     * @return array{
     *     order: Order,
     *     payment: Payment,
     *     amount: string,
     *     provider_amount: int
     * }
     */
    public function createPendingOrder(
        User $user,
        Client $client,
        array $articles,
        PaymentMethod $paymentMethod,
        PaymentProvider $paymentProvider,
        int $gatewayId
    ): array {
        if (!$paymentMethod->requiresProvider()) {
            throw ValidationException::withMessages([
                'payment_method' => (
                    'Ce flux de commande requiert un '
                    .'moyen de paiement externe.'
                ),
            ]);
        }

        if ($paymentProvider !== PaymentProvider::CASHPAY) {
            throw ValidationException::withMessages([
                'payment_provider' => (
                    'Ce fournisseur de paiement '
                    ."n'est pas encore disponible."
                ),
            ]);
        }

        return DB::transaction(function () use (
            $user,
            $client,
            $articles,
            $paymentMethod,
            $paymentProvider,
            $gatewayId
        ): array {
            $salonId = (int) $user->salon_id;

            if (
                (int) $client->salon_id !== $salonId
                || (int) $client->user_id
                    !== (int) $user->id
            ) {
                throw ValidationException::withMessages([
                    'client' => (
                        'Le profil client ne correspond pas '
                        .'à l’utilisateur connecté.'
                    ),
                ]);
            }

            [$requirements, $firstIndexes] =
                $this->aggregateRequirements($articles);

            $stocks = StockItem::query()
                ->where('salon_id', $salonId)
                ->whereIn(
                    'id',
                    array_keys($requirements)
                )
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (
                $stocks->count()
                !== count($requirements)
            ) {
                throw ValidationException::withMessages([
                    'articles.0.article_id' => (
                        'Un article est introuvable '
                        .'pour ce salon.'
                    ),
                ]);
            }

            $total = '0.00';
            $lines = [];

            foreach (
                $requirements
                as $stockItemId => $quantity
            ) {
                $stock = $stocks->get($stockItemId);
                $index = $firstIndexes[$stockItemId];

                if (
                    !$stock
                    || (int) $stock->salon_id
                        !== $salonId
                ) {
                    throw ValidationException::withMessages([
                        "articles.{$index}.article_id" => (
                            'Cet article n’appartient pas '
                            .'au salon courant.'
                        ),
                    ]);
                }

                if (
                    (int) $stock->current_stock
                    < $quantity
                ) {
                    throw ValidationException::withMessages([
                        "articles.{$index}.quantite" => (
                            'La quantité demandée dépasse '
                            .'le stock disponible.'
                        ),
                    ]);
                }

                $unitPrice = $this->money(
                    $stock->unit_price
                );

                $lineTotal = bcmul(
                    $unitPrice,
                    (string) $quantity,
                    2
                );

                $total = bcadd(
                    $total,
                    $lineTotal,
                    2
                );

                $lines[] = [
                    'stock_item_id' => $stock->id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                ];
            }

            $providerAmount = $this
                ->providerAmount($total);

            $order = Order::query()->create([
                'salon_id' => $salonId,
                'id' => (string) Str::uuid(),
                'reference' => (
                    'CMD-'.Str::upper(
                        Str::random(24)
                    )
                ),
                'total_price' => $total,
                'status' => 'pending',
                'user_id' => $user->id,
                'payment_method' => $paymentMethod->value,
            ]);

            foreach ($lines as $line) {
                OrderItem::query()->create([
                    'id' => (string) Str::uuid(),
                    'order_id' => $order->id,
                    'stock_item_id' => (
                        $line['stock_item_id']
                    ),
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                ]);
            }

            $payment = Payment::query()->create([
                'salon_id' => $salonId,
                'client_id' => $client->id,
                'reservation_id' => null,
                'order_id' => $order->id,
                'amount' => $total,
                'purpose' => 'full',
                'payment_method' => $paymentMethod->value,
                'payment_provider' => $paymentProvider->value,
                'status' => 'pending',
                'paid_at' => null,
                'transaction_id' => (
                    'TMP-'.Str::uuid()
                ),
                'details' => [
                    'gateway_id' => $gatewayId,
                ],
            ]);

            return [
                'order' => $order,
                'payment' => $payment,
                'amount' => $total,
                'provider_amount' => $providerAmount,
            ];
        }, 3);
    }

    public function attachProviderReference(
        Payment $payment,
        string $reference
    ): Payment {
        return DB::transaction(function () use (
            $payment,
            $reference
        ): Payment {
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->getKey());

            if ($lockedPayment->status !== 'pending') {
                throw ValidationException::withMessages([
                    'payment' => (
                        'Le paiement n’est plus '
                        .'en attente.'
                    ),
                ]);
            }

            $lockedPayment->transaction_id = $reference;
            $lockedPayment->save();

            return $lockedPayment->fresh();
        }, 3);
    }

    public function markInitializationFailed(
        Order $order,
        Payment $payment
    ): void {
        DB::transaction(function () use (
            $order,
            $payment
        ): void {
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->find($payment->getKey());

            if (
                !$lockedPayment
                || $lockedPayment->status === 'paid'
            ) {
                return;
            }

            $lockedPayment->status = 'failed';
            $lockedPayment->paid_at = null;
            $lockedPayment->save();

            $lockedOrder = Order::query()
                ->lockForUpdate()
                ->find($order->getKey());

            if (
                $lockedOrder
                && $lockedOrder->status !== 'paid'
            ) {
                $lockedOrder->status = 'cancelled';
                $lockedOrder->save();
            }
        }, 3);
    }

    /**
     * @param array<int, array{
     *     article_id: int,
     *     quantite: int
     * }> $articles
     *
     * @return array{
     *     0: array<int, int>,
     *     1: array<int, int>
     * }
     */
    private function aggregateRequirements(
        array $articles
    ): array {
        $requirements = [];
        $firstIndexes = [];

        foreach ($articles as $index => $article) {
            $stockItemId = (int) $article['article_id'];
            $quantity = (int) $article['quantite'];

            $requirements[$stockItemId] = (
                $requirements[$stockItemId] ?? 0
            ) + $quantity;

            $firstIndexes[$stockItemId] ??= $index;
        }

        ksort($requirements);

        return [$requirements, $firstIndexes];
    }

    private function providerAmount(
        string $amount
    ): int {
        $integerAmount = (int) $amount;

        if (
            bccomp(
                $amount,
                bcadd((string) $integerAmount, '0', 2),
                2
            ) !== 0
        ) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Le montant doit être exprimé '
                    .'sans fraction pour ce prestataire.'
                ),
            ]);
        }

        if ($integerAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => (
                    'Le montant de la commande '
                    .'doit être positif.'
                ),
            ]);
        }

        return $integerAmount;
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
}
