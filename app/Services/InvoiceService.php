<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Visit;
use App\Support\Api;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Factures : validation, total recalculé, numérotation FA-AAAA-NNNN, paiement, annulation. */
class InvoiceService
{
    public const METHODS = ['mixx', 'moov', 'xpress', 'card', 'cash'];

    public function serialize(Invoice $i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'issued_on' => Api::day($i->issued_on),
            'client_id' => $i->client_id,
            'client_name' => (string) $i->client_name,
            'client_phone' => (string) $i->client_phone,
            'lines' => array_values($i->lines ?? []),
            'discount' => (int) $i->discount,
            'total' => (int) $i->total,
            'status' => $i->status,
            'payment_method' => $i->payment_method,
            'payment_reference' => $i->payment_reference,
            'paid_on' => Api::day($i->paid_on),
            'delivery' => $i->delivery ?: null,
            'note' => $i->note,
            'visit_id' => $i->visit_id,
            'order_id' => $i->order_id,
            'created_at' => Api::iso($i->created_at),
        ];
    }

    /** Factures d'un client (hors annulées), les plus récentes d'abord. */
    public function forClient(int $clientId): array
    {
        return Invoice::where('client_id', $clientId)->where('status', '!=', 'cancelled')
            ->orderByDesc('issued_on')->orderByDesc('id')->get()->map(fn ($i) => $this->serialize($i))->all();
    }

    public static function lineTotal(array $l): int
    {
        return (int) round(((float) $l['quantity']) * ((int) $l['unit_price']));
    }

    public static function subtotal(array $lines): int
    {
        return array_sum(array_map([self::class, 'lineTotal'], $lines));
    }

    private static function digits(string $v): int
    {
        return strlen(preg_replace('/\D/', '', $v));
    }

    /** Valide le corps (mêmes règles que validateInvoiceForm) et renvoie les données propres. */
    public function validated(array $in): array
    {
        $e = [];
        $name = trim((string) ($in['client_name'] ?? ''));
        if ($name === '') {
            $e['client_name'] = 'Indiquez le nom du client.';
        } elseif (mb_strlen($name) > 80) {
            $e['client_name'] = 'Le nom est trop long (80 caractères au maximum).';
        }
        $phoneRaw = trim((string) ($in['client_phone'] ?? ''));
        if ($phoneRaw !== '' && (self::digits($phoneRaw) < 8 || self::digits($phoneRaw) > 15)) {
            $e['client_phone'] = 'Ce numéro semble incomplet. Exemple : +228 90 00 00 00.';
        }
        $issued = (string) ($in['issued_on'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $issued) || ! checkdate((int) substr($issued, 5, 2), (int) substr($issued, 8, 2), (int) substr($issued, 0, 4))) {
            $e['issued_on'] = 'Choisissez la date de la facture.';
        }

        $lines = [];
        $rawLines = is_array($in['lines'] ?? null) ? $in['lines'] : [];
        foreach ($rawLines as $l) {
            if (! is_array($l)) {
                continue;
            }
            $label = trim((string) ($l['label'] ?? ''));
            $price = $l['unit_price'] ?? 0;
            if ($label === '' && (! is_numeric($price) || (float) $price == 0.0)) {
                continue; // ligne vide ignorée
            }
            $service = ($l['kind'] ?? '') === 'service';
            $lines[] = [
                'kind' => $service ? 'service' : 'product', 'label' => $label,
                'quantity' => $service ? 1 : ($l['quantity'] ?? 1),
                'duration_minutes' => $service ? ($l['duration_minutes'] ?? null) : null,
                'unit_price' => $price,
            ];
        }
        $lineError = null;
        if (! $lines) {
            $lineError = 'Ajoutez au moins une ligne : un soin ou un produit.';
        } elseif (count($lines) > 30) {
            $lineError = 'Une facture ne peut pas avoir plus de 30 lignes.';
        } else {
            foreach ($lines as $l) {
                if ($l['label'] === '') {
                    $lineError = 'Chaque ligne a besoin d’un nom.';
                } elseif (mb_strlen($l['label']) > 120) {
                    $lineError = 'Un nom de ligne est trop long (120 caractères au maximum).';
                } elseif (! is_numeric($l['unit_price']) || (float) $l['unit_price'] < 0 || (float) $l['unit_price'] != floor((float) $l['unit_price']) || (float) $l['unit_price'] > 100_000_000) {
                    $lineError = 'Vérifiez les prix : ce sont des nombres entiers, par exemple 15 000.';
                } elseif ($l['kind'] === 'product' && (! is_numeric($l['quantity']) || (float) $l['quantity'] <= 0 || (float) $l['quantity'] > 9999)) {
                    $lineError = 'Vérifiez les quantités : la quantité d’un produit est au moins 1.';
                } elseif ($l['kind'] === 'service' && (! is_numeric($l['duration_minutes']) || (int) $l['duration_minutes'] != $l['duration_minutes'] || $l['duration_minutes'] < 5 || $l['duration_minutes'] > 720)) {
                    $lineError = 'Choisissez la durée de chaque soin.';
                }
                if ($lineError) {
                    break;
                }
            }
        }

        $delivery = null;
        if (! empty($in['delivery']) && is_array($in['delivery'])) {
            $addr = trim((string) ($in['delivery']['address'] ?? ''));
            $dphone = trim((string) ($in['delivery']['phone'] ?? ''));
            if ($addr === '' || mb_strlen($addr) > 200) {
                $e['delivery.address'] = $addr === '' ? 'Indiquez l’adresse de livraison.' : 'L’adresse est trop longue (200 caractères au maximum).';
            }
            if (self::digits($dphone) < 8 || self::digits($dphone) > 15) {
                $e['delivery.phone'] = 'Indiquez un numéro pour joindre le client à la livraison.';
            }
            $delivery = ['address' => $addr, 'phone' => Api::phone($dphone)];
            if (! $lineError && ! collect($lines)->contains(fn ($l) => $l['kind'] === 'product')) {
                $lineError = 'Une livraison concerne des produits : ajoutez-en un, ou retirez la livraison.';
            }
        }
        if ($lineError) {
            $e['lines'] = $lineError;
        }

        $discount = $in['discount'] ?? 0;
        if (! is_numeric($discount) || (float) $discount < 0 || (float) $discount != floor((float) $discount)) {
            $e['discount'] = 'La réduction est un montant entier, par exemple 2 000.';
        } elseif (! isset($e['lines']) && (int) $discount > self::subtotal($lines)) {
            $e['discount'] = 'La réduction ne peut pas dépasser le total des lignes.';
        }

        $note = isset($in['note']) ? trim((string) $in['note']) : '';
        if (mb_strlen($note) > 300) {
            $e['note'] = 'La note est trop longue (300 caractères au maximum).';
        }

        $clientId = ! empty($in['client_id']) ? (int) $in['client_id'] : null;
        if ($clientId && ! Client::whereKey($clientId)->exists()) {
            $e['client_id'] = 'Ce client n’existe plus.';
        }
        $visitId = ! empty($in['visit_id']) ? (int) $in['visit_id'] : null;
        if ($visitId && ! Visit::whereKey($visitId)->exists()) {
            $e['visit_id'] = 'Ce passage n’existe plus.';
        } elseif ($visitId && Invoice::where('visit_id', $visitId)->where('status', '!=', 'cancelled')->exists()) {
            $e['visit_id'] = 'Une facture existe déjà pour ce passage.';
        }
        $orderId = ! empty($in['order_id']) ? (int) $in['order_id'] : null;
        if ($orderId && ! Order::whereKey($orderId)->exists()) {
            $e['order_id'] = 'Cette commande n’existe plus.';
        } elseif ($orderId && Invoice::where('order_id', $orderId)->where('status', '!=', 'cancelled')->exists()) {
            $e['order_id'] = 'Une facture existe déjà pour cette commande.';
        }

        if ($e) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $e));
        }

        $lines = array_map(fn ($l) => [
            'kind' => $l['kind'], 'label' => $l['label'],
            'quantity' => $l['kind'] === 'service' ? 1 : $l['quantity'] + 0,
            'duration_minutes' => $l['kind'] === 'service' ? (int) $l['duration_minutes'] : null,
            'unit_price' => (int) $l['unit_price'],
        ], $lines);

        return [
            'client_id' => $clientId, 'client_name' => $name, 'client_phone' => $phoneRaw === '' ? '' : Api::phone($phoneRaw),
            'issued_on' => $issued, 'lines' => $lines, 'discount' => (int) $discount,
            'total' => max(0, self::subtotal($lines) - (int) $discount),
            'delivery' => $delivery, 'note' => $note === '' ? null : $note, 'visit_id' => $visitId, 'order_id' => $orderId,
        ];
    }

    /** Crée la facture (statut « à payer ») avec un numéro séquentiel par année. */
    public function create(array $in): Invoice
    {
        $data = $this->validated($in);
        $year = substr($data['issued_on'], 0, 4);

        for ($try = 0; ; $try++) {
            try {
                return DB::transaction(function () use ($data, $year) {
                    $last = Invoice::where('number', 'like', "FA-{$year}-%")->lockForUpdate()
                        ->orderByRaw('length(number) desc')->orderByDesc('number')->value('number');
                    $next = $last ? ((int) substr($last, strlen("FA-{$year}-")) + 1) : 1;

                    return Invoice::create($data + ['number' => sprintf('FA-%s-%04d', $year, $next), 'status' => 'unpaid']);
                });
            } catch (QueryException $e) {
                if ($try >= 5 || ! str_contains(strtolower($e->getMessage()), 'unique')) {
                    throw $e;
                }
            }
        }
    }

    /** Enregistre le paiement d'une facture à payer ; 409 sinon. */
    public function pay(Invoice $invoice, array $in): Invoice
    {
        $e = [];
        $method = $in['method'] ?? null;
        if (! in_array($method, self::METHODS, true)) {
            $e['method'] = 'Choisissez le moyen de paiement.';
        }
        $ref = isset($in['reference']) ? trim((string) $in['reference']) : '';
        if (mb_strlen($ref) > 60) {
            $e['reference'] = 'La référence est trop longue (60 caractères au maximum).';
        } elseif ($method === 'card' && preg_match('/^[\d\s-]{13,23}$/', $ref) && self::digits($ref) >= 13) {
            $e['reference'] = 'N’enregistrez jamais un numéro de carte : indiquez seulement le n° d’autorisation.';
        }
        $paid = (string) ($in['paid_on'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $paid) || ! checkdate((int) substr($paid, 5, 2), (int) substr($paid, 8, 2), (int) substr($paid, 0, 4))) {
            $e['paid_on'] = 'Choisissez la date du paiement.';
        }
        if ($e) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $e));
        }

        return DB::transaction(function () use ($invoice, $method, $ref, $paid) {
            $fresh = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== 'unpaid') {
                abort(409, $fresh->status === 'paid' ? 'Cette facture est déjà payée.' : 'Une facture annulée ne peut pas être payée.');
            }
            $fresh->update(['status' => 'paid', 'payment_method' => $method, 'payment_reference' => $ref === '' ? null : $ref, 'paid_on' => $paid]);

            return $fresh;
        });
    }

    public function cancel(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice) {
            $fresh = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== 'unpaid') {
                abort(409, $fresh->status === 'paid' ? 'Une facture payée ne peut pas être annulée ici.' : 'Cette facture est déjà annulée.');
            }
            $fresh->update(['status' => 'cancelled']);

            return $fresh;
        });
    }
}
