<?php

namespace App\Services;

use App\Models\Address;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\User;
use App\Support\Api;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Création, annulation et sérialisation des commandes de la boutique. */
class OrderService
{
    public const HOURS = ['08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00'];
    public const MAX_DAYS = 30;

    public function __construct(private OrderPayments $payments) {}

    /** @return array{0: Order, 1: bool} commande + true si elle vient d'être créée */
    public function create(User $user, array $in): array
    {
        $key = $in['idempotency_key'] ?? null;
        if ($key && ($old = Order::where('user_id', $user->id)->where('idempotency_key', $key)->first())) {
            return [$old, false];
        }

        $delivery = $in['reception'] === 'delivery';
        $this->checkSlot($delivery, $in);

        $wanted = [];
        foreach ($in['lines'] as $l) {
            $wanted[(int) $l['product_id']] = ($wanted[(int) $l['product_id']] ?? 0) + (int) $l['quantity'];
        }
        ksort($wanted);

        try {
            $order = DB::transaction(function () use ($user, $in, $delivery, $wanted, $key) {
                $zone = null;
                $info = null;
                if ($delivery) {
                    $address = Address::where('user_id', $user->id)->find($in['address_id'] ?? 0);
                    if (! $address) {
                        throw ValidationException::withMessages(['address_id' => ['Choisissez une adresse de livraison.']]);
                    }
                    if (DeliveryZone::exists()) {
                        $zone = DeliveryZone::find($in['zone_id'] ?? 0);
                        if (! $zone) {
                            throw ValidationException::withMessages(['zone_id' => ['Choisissez votre zone de livraison.']]);
                        }
                    }
                    $info = [
                        'address' => $address->district.', '.$address->city.($address->details ? ' — '.$address->details : ''),
                        'recipient' => $address->recipient, 'phone' => $address->phone,
                        'date' => $in['delivery_date'], 'time' => $in['delivery_time'],
                    ];
                }

                $products = OrderStock::lockAndCheck($wanted);
                $subtotal = 0;
                foreach ($wanted as $id => $qty) {
                    $subtotal += (int) $products[$id]->unit_price * $qty;
                }
                $fee = $zone ? (int) $zone->fee : 0;

                $order = Order::create([
                    'number' => $this->nextNumber(), 'user_id' => $user->id, 'client_id' => $user->client_id,
                    'status' => 'pending_payment', 'reception' => $in['reception'],
                    'subtotal' => $subtotal, 'delivery_fee' => $fee, 'total' => $subtotal + $fee,
                    'zone_id' => $zone?->id, 'zone_name' => $zone?->name, 'delivery_delay' => $zone && $zone->delay !== '' ? $zone->delay : null,
                    'delivery' => $info, 'payment_method' => $in['payment_method'],
                    'client_name' => $user->name, 'client_phone' => (string) $user->phone, 'idempotency_key' => $key,
                ]);
                foreach ($wanted as $id => $qty) {
                    $order->lines()->create(['product_id' => $id, 'name' => $products[$id]->name, 'quantity' => $qty, 'unit_price' => (int) $products[$id]->unit_price]);
                }
                OrderStock::take($order, $wanted);

                return $order;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Deux requêtes identiques en même temps : la seconde retrouve la commande de la première.
            $old = $key ? Order::where('user_id', $user->id)->where('idempotency_key', $key)->first() : null;
            if (! $old) {
                throw $e;
            }

            return [$old, false];
        }

        return [$this->payments->start($order, $in['payment_method']), true];
    }

    /** Annule une commande non payée et rend le stock. */
    public function cancel(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! $order->isPayable()) {
                throw ValidationException::withMessages(['status' => ['Une commande payée ne s’annule pas ici : contactez le salon.']]);
            }
            OrderStock::release($order);
            $order->forceFill(['status' => 'cancelled'])->save();

            return $order;
        });
    }

    /** Nouveau paiement pour une commande en attente ou échouée. */
    public function pay(Order $order, string $method): Order
    {
        $order = DB::transaction(function () use ($order, $method) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! $order->isPayable()) {
                throw ValidationException::withMessages(['status' => ['Cette commande ne peut plus être payée.']]);
            }
            OrderStock::retake($order);
            $order->forceFill(['status' => 'pending_payment', 'payment_method' => $method])->save();

            return $order;
        });

        return $this->payments->start($order, $method);
    }

    private function checkSlot(bool $delivery, array $in): void
    {
        if (! $delivery) {
            return;
        }
        $now = Carbon::now();
        $date = $in['delivery_date'] ?? null;
        $time = $in['delivery_time'] ?? null;
        $err = [];
        if (! $date) {
            $err['delivery_date'] = ['Choisissez le jour de livraison.'];
        } elseif ($date < $now->toDateString()) {
            $err['delivery_date'] = ['Ce jour est déjà passé.'];
        } elseif ($date > $now->copy()->addDays(self::MAX_DAYS)->toDateString()) {
            $err['delivery_date'] = ['Choisissez un jour dans les '.self::MAX_DAYS.' prochains jours.'];
        }
        if (! $time) {
            $err['delivery_time'] = ['Choisissez l’heure de livraison.'];
        } elseif (! in_array($time, self::HOURS, true)) {
            $err['delivery_time'] = ['Cette heure n’est pas proposée.'];
        } elseif (! isset($err['delivery_date']) && $date === $now->toDateString() && $time <= $now->format('H:i')) {
            $err['delivery_time'] = ['Cette heure est déjà passée.'];
        }
        if ($err) {
            throw ValidationException::withMessages($err);
        }
    }

    /** CO-AAAA-NNNN, compteur annuel verrouillé (à appeler dans une transaction). */
    private function nextNumber(): string
    {
        $year = (int) now()->format('Y');
        DB::table('order_counters')->insertOrIgnore(['year' => $year, 'last' => 0]);
        $last = (int) DB::table('order_counters')->where('year', $year)->lockForUpdate()->value('last') + 1;
        DB::table('order_counters')->where('year', $year)->update(['last' => $last]);

        return sprintf('CO-%d-%04d', $year, $last);
    }

    /** $view : client | admin | employee (l'employé ne voit aucun montant). */
    public function serialize(Order $o, string $view = 'client'): array
    {
        $o->loadMissing(['lines', 'staff', 'invoice']);
        $client = $view === 'client';
        $money = $view !== 'employee';
        $url = null;
        if ($client && $o->isPayable()) {
            $url = $o->payments()->where('status', 'pending')->orderByDesc('id')->value('payment_url');
        }

        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'reception' => $o->reception,
            'lines' => $o->lines->map(fn ($l) => ['product_id' => $l->product_id, 'name' => $l->name, 'quantity' => (int) $l->quantity, 'unit_price' => $money ? (int) $l->unit_price : 0])->values()->all(),
            'subtotal' => $money ? (int) $o->subtotal : 0,
            'delivery_fee' => $money ? (int) $o->delivery_fee : 0,
            'total' => $money ? (int) $o->total : 0,
            'zone_name' => $o->zone_name, 'delivery_delay' => $o->delivery_delay, 'delivery' => $o->delivery,
            'payment_method' => $money ? $o->payment_method : null,
            'payment_url' => $url,
            'client_id' => $o->client_id, 'client_name' => $o->client_name, 'client_phone' => $o->client_phone,
            'invoice_id' => $money ? $o->invoice?->id : null,
            'staff_id' => $client ? null : $o->staff_id,
            'staff_name' => $client ? null : $o->staff?->name,
            'paid_on' => $money ? Api::day($o->paid_at) : null,
            'created_at' => Api::iso($o->created_at),
        ];
    }
}
