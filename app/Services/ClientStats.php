<?php

namespace App\Services;

use App\Models\Client;
use App\Support\Api;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Chiffres d'un client calculés à partir de ses passages. */
class ClientStats
{
    /** Requête Client avec visits_count, spent_sum, last_visit (sous-requêtes) et le coiffeur référent. */
    public static function query(): Builder
    {
        $sub = fn (string $expr) => DB::table('visits')->selectRaw($expr)->whereColumn('visits.client_id', 'clients.id');

        return Client::query()->select('clients.*')
            ->selectSub($sub('count(*)'), 'visits_count')
            ->selectSub($sub('coalesce(sum(amount),0)'), 'spent_sum')
            ->selectSub($sub('max(visited_on)'), 'last_visit')
            ->with('staff:id,name');
    }

    /** Fiche avec chiffres, ou null. */
    public static function find(int $id): ?Client
    {
        return self::query()->where('clients.id', $id)->first();
    }

    public static function visitsCount(int $clientId): int
    {
        return (int) DB::table('visits')->where('client_id', $clientId)->count();
    }

    /** AdminClient. $isAdmin = false : total_spent = null (compte employé). Le client doit venir de query()/find(). */
    public static function serialize(Client $c, bool $isAdmin): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => (string) $c->phone,
            'note' => $c->note,
            'visits_count' => (int) ($c->visits_count ?? 0),
            'total_spent' => $isAdmin ? Api::money($c->spent_sum ?? 0) : null,
            'last_visit_on' => Api::day($c->last_visit ?? null),
            'created_at' => Api::iso($c->created_at),
            'staff_id' => $c->staff?->id,
            'staff_name' => $c->staff?->name,
            'referrer_id' => $c->referrer_id,
        ];
    }
}
