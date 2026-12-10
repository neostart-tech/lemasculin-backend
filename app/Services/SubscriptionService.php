<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Package;
use App\Models\Subscription;
use App\Support\Api;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Abonnements : vente, état, séances utilisées (une venue = une séance par jour). */
class SubscriptionService
{
    public static function today(): string
    {
        return now()->toDateString();
    }

    /** id d'abonnement => jours distincts d'utilisation (triés). */
    public function usage(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $out = [];
        $rows = DB::table('visits')->whereIn('subscription_id', $ids)->select('subscription_id', 'visited_on')->distinct()->orderBy('visited_on')->get();
        foreach ($rows as $r) {
            $out[$r->subscription_id][] = substr((string) $r->visited_on, 0, 10);
        }

        return $out;
    }

    /** Jours d'utilisation d'un abonnement. */
    public function usedOn(int $subscriptionId): array
    {
        return $this->usage([$subscriptionId])[$subscriptionId] ?? [];
    }

    /** active | used_up | expired | cancelled. */
    public function state(Subscription $s, int $sessionsUsed, ?string $today = null): string
    {
        $today ??= self::today();
        if ($s->cancelled_on) {
            return 'cancelled';
        }
        if ($sessionsUsed >= $s->sessions_total) {
            return 'used_up';
        }

        return $today > Api::day($s->ends_on) ? 'expired' : 'active';
    }

    /** AdminSubscription. $isAdmin = false : amount null et used_on limité à aujourd'hui. $usedOn : jours déjà chargés (optionnel). */
    public function serialize(Subscription $s, bool $isAdmin, ?array $usedOn = null): array
    {
        $s->loadMissing('client');
        $used = $usedOn ?? $this->usedOn($s->id);
        $today = self::today();

        return [
            'id' => $s->id,
            'client_id' => $s->client_id,
            'client_name' => $s->client?->name ?? '',
            'client_phone' => (string) ($s->client?->phone ?? ''),
            'package_id' => $s->package_id,
            'package_name' => $s->package_name,
            'services' => array_values($s->services ?? []),
            'sessions_total' => (int) $s->sessions_total,
            'sessions_used' => count($used),
            'used_on' => $isAdmin ? $used : array_values(array_filter($used, fn ($d) => $d === $today)),
            'sold_on' => Api::day($s->sold_on),
            'starts_on' => Api::day($s->starts_on),
            'ends_on' => Api::day($s->ends_on),
            'amount' => $isAdmin ? Api::money($s->amount) : null,
            'cancelled_on' => Api::day($s->cancelled_on),
            'note' => $s->note,
            'created_at' => Api::iso($s->created_at),
        ];
    }

    /** Sérialise plusieurs abonnements avec une seule requête d'usage. */
    public function serializeMany(Collection $subs, bool $isAdmin): array
    {
        $usage = $this->usage($subs->pluck('id')->all());

        return $subs->map(fn ($s) => $this->serialize($s, $isAdmin, $usage[$s->id] ?? []))->values()->all();
    }

    /** Abonnements d'un client (« Mon espace » : $isAdmin=false, pas de montant). $onlyActive : seulement ceux en cours. */
    public function forClient(int $clientId, bool $isAdmin = false, bool $onlyActive = false): array
    {
        $subs = Subscription::with('client')->where('client_id', $clientId)->orderByDesc('sold_on')->orderByDesc('id')->get();
        $rows = $this->serializeMany($subs, $isAdmin);
        if ($onlyActive) {
            $today = self::today();
            $rows = array_values(array_filter($rows, fn ($r) => $r['cancelled_on'] === null && $r['sessions_used'] < $r['sessions_total'] && $today <= $r['ends_on']));
        }

        return $rows;
    }

    /** Vend un forfait : le forfait est recopié, ends_on = starts_on + validité − 1. */
    public function sell(Client $client, Package $package, string $startsOn, int $amount, ?string $note): Subscription
    {
        return DB::transaction(function () use ($client, $package, $startsOn, $amount, $note) {
            $package->loadMissing('services');

            return Subscription::create([
                'client_id' => $client->id,
                'package_id' => $package->id,
                'package_name' => $package->name,
                'services' => $package->services->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()->all(),
                'sessions_total' => $package->sessions,
                'sold_on' => self::today(),
                'starts_on' => $startsOn,
                'ends_on' => Carbon::parse($startsOn)->addDays(max(1, (int) $package->validity_days) - 1)->toDateString(),
                'amount' => $amount,
                'note' => $note,
            ]);
        });
    }
}
