<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Réservation du stock d'une commande : décrémenté à la création, restitué si annulée ou échouée. */
class OrderStock
{
    /**
     * Verrouille les produits demandés ({product_id => quantité}) et contrôle actifs + stock.
     * À appeler dans une transaction. Renvoie les produits indexés par id.
     */
    public static function lockAndCheck(array $wanted, string $field = 'lines'): Collection
    {
        $products = Product::whereIn('id', array_keys($wanted))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($wanted as $id => $qty) {
            $p = $products->get($id);
            if (! $p) {
                throw ValidationException::withMessages([$field => ["Un produit de votre panier n'existe plus."]]);
            }
            if (! $p->is_active) {
                throw ValidationException::withMessages([$field => ["« {$p->name} » n'est plus disponible."]]);
            }
            if ($p->current_stock < $qty) {
                $left = max(0, (int) $p->current_stock);
                throw ValidationException::withMessages([$field => ["Stock insuffisant pour « {$p->name} » : il en reste {$left} et vous en demandez {$qty}."]]);
            }
        }

        return $products;
    }

    /** Quantités par produit d'une commande existante. */
    public static function wantedOf(Order $order): array
    {
        $wanted = [];
        foreach ($order->lines()->whereNotNull('product_id')->get() as $line) {
            $wanted[$line->product_id] = ($wanted[$line->product_id] ?? 0) + $line->quantity;
        }
        ksort($wanted);

        return $wanted;
    }

    /** Retire le stock (déjà contrôlé) et marque la commande comme réservée. */
    public static function take(Order $order, array $wanted): void
    {
        foreach ($wanted as $id => $qty) {
            Product::where('id', $id)->decrement('current_stock', $qty);
        }
        $order->forceFill(['stock_reserved' => true])->save();
    }

    /** Re-réserve le stock après un échec (contrôle strict : 422 si plus assez). */
    public static function retake(Order $order): void
    {
        if ($order->stock_reserved) {
            return;
        }
        $wanted = self::wantedOf($order);
        self::lockAndCheck($wanted);
        self::take($order, $wanted);
    }

    /** Restitue le stock une seule fois. */
    public static function release(Order $order): void
    {
        if (! $order->stock_reserved) {
            return;
        }
        foreach (self::wantedOf($order) as $id => $qty) {
            Product::where('id', $id)->increment('current_stock', $qty);
        }
        $order->forceFill(['stock_reserved' => false])->save();
    }
}
