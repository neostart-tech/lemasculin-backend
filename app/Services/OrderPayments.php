<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\PaymentEvent;
use App\Payments\PaymentManager;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Seul endroit où l'état de paiement d'une commande change (jamais depuis le front).
 * Il ne connaît le prestataire que par l'interface PaymentProvider.
 */
class OrderPayments
{
    public function __construct(private PaymentManager $manager) {}

    /** Nouvelle tentative de paiement pour une commande payable. Renvoie la commande à jour. */
    public function start(Order $order, string $method): Order
    {
        $provider = $this->manager->driver();
        $init = $provider->initiate($order, $method);

        Payment::create([
            'order_id' => $order->id,
            'provider' => $provider->name(),
            'method' => $method,
            'reference' => $init->reference,
            'amount' => $order->total,
            'status' => 'pending',
            'payment_url' => $init->paymentUrl,
        ]);

        if ($init->immediate) {
            $this->apply(new PaymentEvent($init->reference, $init->immediate, ['immediate' => true], (int) $order->total));
        }

        return $order->refresh();
    }

    /**
     * Applique une notification de façon idempotente.
     * Renvoie : applied | ignored (référence déjà traitée) | unknown | amount_mismatch.
     */
    public function apply(PaymentEvent $event): string
    {
        return DB::transaction(function () use ($event) {
            $payment = Payment::where('reference', $event->reference)->lockForUpdate()->first();
            if (! $payment) {
                return 'unknown';
            }
            if ($payment->status !== 'pending') {
                return 'ignored';
            }
            if ($event->amount !== null && $event->amount !== (int) $payment->amount) {
                Log::warning('Paiement : montant reçu différent du montant attendu.', ['reference' => $event->reference, 'attendu' => $payment->amount, 'recu' => $event->amount]);

                return 'amount_mismatch';
            }

            $order = Order::lockForUpdate()->findOrFail($payment->order_id);
            $payment->payload = ['event' => $event->payload];

            if ($event->status === 'succeeded') {
                $payment->status = 'succeeded';
                $payment->save();
                if ($order->isPayable()) {
                    if (! $order->stock_reserved) {
                        // Argent reçu après un échec : on reprend le stock sans bloquer la commande.
                        foreach (OrderStock::wantedOf($order) as $id => $qty) {
                            Product::where('id', $id)->decrement('current_stock', $qty);
                        }
                        $order->stock_reserved = true;
                    }
                    $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'payment_method' => $payment->method ?: $order->payment_method])->save();
                } elseif ($order->status !== 'paid') {
                    Log::warning('Paiement reçu pour une commande qui ne l\'attend plus : remboursement à prévoir.', ['order' => $order->number, 'reference' => $payment->reference]);
                }

                return 'applied';
            }

            $payment->status = 'failed';
            $payment->save();
            // Une ancienne tentative qui échoue ne casse pas la tentative en cours.
            $latestId = Payment::where('order_id', $order->id)->max('id');
            if ($order->status === 'pending_payment' && (int) $latestId === (int) $payment->id) {
                OrderStock::release($order);
                $order->forceFill(['status' => 'payment_failed'])->save();
            }

            return 'applied';
        });
    }
}
