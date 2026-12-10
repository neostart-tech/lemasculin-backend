<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ReferralTier;
use App\Models\User;
use App\Support\Api;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Règles du parrainage (voir utils/referral.ts du front). */
class ReferralService
{
    /** Paliers du plus bas au plus haut. */
    public function tiers(): Collection
    {
        return ReferralTier::orderBy('referrals_required')->orderBy('id')->get();
    }

    public function serializeTier(ReferralTier $t): array
    {
        return [
            'id' => $t->id, 'referrals_required' => (int) $t->referrals_required, 'kind' => $t->kind,
            'value' => (int) $t->value, 'created_at' => Api::iso($t->created_at),
        ];
    }

    /** Clients parrainés : [{id,name,visits_count}]. */
    public function referees(int $clientId): array
    {
        return Client::query()->where('referrer_id', $clientId)->orderBy('name')
            ->select('clients.id', 'clients.name')
            ->selectSub(DB::table('visits')->selectRaw('count(*)')->whereColumn('visits.client_id', 'clients.id'), 'visits_count')
            ->get()->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'visits_count' => (int) $r->visits_count])->all();
    }

    /** Nombre de parrainés qui comptent (au moins un passage). */
    public function counted(int $clientId): int
    {
        return (int) Client::query()->where('referrer_id', $clientId)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('visits')->whereColumn('visits.client_id', 'clients.id'))
            ->count();
    }

    /** tier_id => jour (AAAA-MM-JJ) où la réduction a servi. */
    public function usedTiers(int $clientId): array
    {
        return DB::table('visits')->where('client_id', $clientId)->whereNotNull('referral_tier_id')
            ->selectRaw('referral_tier_id, min(visited_on) as day')->groupBy('referral_tier_id')
            ->pluck('day', 'referral_tier_id')->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }

    /** Réductions du client : locked | available | used. */
    public function rewards(int $clientId): array
    {
        $counted = $this->counted($clientId);
        $used = $this->usedTiers($clientId);

        return $this->tiers()->map(function (ReferralTier $t) use ($counted, $used) {
            $usedOn = $used[$t->id] ?? null;

            return [
                'tier_id' => $t->id, 'referrals_required' => (int) $t->referrals_required, 'kind' => $t->kind, 'value' => (int) $t->value,
                'status' => $usedOn ? 'used' : ($counted >= $t->referrals_required ? 'available' : 'locked'),
                'used_on' => $usedOn,
            ];
        })->all();
    }

    /** Statut d'un palier pour un client : locked | available | used. */
    public function rewardStatus(int $clientId, ReferralTier $tier): string
    {
        foreach ($this->rewards($clientId) as $r) {
            if ($r['tier_id'] === $tier->id) {
                return $r['status'];
            }
        }

        return 'locked';
    }

    /** Gérant : toujours ; équipe : seulement tant que le client n'est jamais venu. */
    public function canChangeReferrer(Client $client, ?User $actor): bool
    {
        return ($actor && $actor->isAdmin()) || ClientStats::visitsCount($client->id) === 0;
    }

    /** ClientReferral (GET /admin/clients/{id}/referral, et « Mon espace »). */
    public function forClient(Client $client, bool $canChangeReferrer): array
    {
        $referrer = $client->referrer_id ? Client::find($client->referrer_id) : null;
        $referees = $this->referees($client->id);

        return [
            'referrer' => $referrer ? ['id' => $referrer->id, 'name' => $referrer->name] : null,
            'referees' => $referees,
            'counted' => count(array_filter($referees, fn ($r) => $r['visits_count'] > 0)),
            'rewards' => $this->rewards($client->id),
            'can_change_referrer' => $canChangeReferrer,
        ];
    }

    /** Réduction en FCFA : pourcentage arrondi ou somme fixe, jamais plus que le prix. */
    public function computeDiscount(int $price, ReferralTier $tier): int
    {
        if ($price <= 0) {
            return 0;
        }
        $raw = $tier->kind === 'percent' ? (int) round($price * $tier->value / 100) : (int) $tier->value;

        return max(0, min($raw, $price));
    }

    /** Le parrain existe, n'est pas le client lui-même, ni quelqu'un qu'il a lui-même parrainé. */
    public function assertValidReferrer(int $referrerId, ?int $selfId): void
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['referrer_id' => [$m]]);
        $referrer = Client::find($referrerId);
        if (! $referrer) {
            $fail('Ce client n’existe plus. Choisissez-en un autre.');
        }
        if ($selfId && $referrerId === $selfId) {
            $fail('Un client ne peut pas se parrainer lui-même.');
        }
        $cursor = $referrer;
        for ($i = 0; $selfId && $cursor && $cursor->referrer_id && $i < 50; $i++) {
            if ($cursor->referrer_id === $selfId) {
                $fail("{$referrer->name} a lui-même été parrainé par ce client.");
            }
            $cursor = Client::find($cursor->referrer_id);
        }
    }
}
