<?php

namespace App\Services;

use App\Models\Package;
use App\Support\Api;

class PackageService
{
    /** AdminPackage. */
    public function serialize(Package $p): array
    {
        $p->loadMissing('services');

        return [
            'id' => $p->id,
            'name' => $p->name,
            'description' => (string) $p->description,
            'services' => $p->services->sortBy('id')->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()->all(),
            'sessions' => (int) $p->sessions,
            'validity_days' => (int) $p->validity_days,
            'price' => $p->price ? Api::money($p->price) : null,
            'is_active' => (bool) $p->is_active,
            'show_on_site' => (bool) $p->is_active && (bool) $p->show_on_site,
            'created_at' => Api::iso($p->created_at),
        ];
    }

    /** PublicPackage : aucune donnée de gestion. */
    public function serializePublic(Package $p): array
    {
        $p->loadMissing('services');

        return [
            'id' => $p->id,
            'name' => $p->name,
            'description' => (string) $p->description,
            'services' => $p->services->sortBy('id')->pluck('name')->values()->all(),
            'sessions' => (int) $p->sessions,
            'validity_days' => (int) $p->validity_days,
            'price' => $p->price ? Api::money($p->price) : null,
        ];
    }
}
