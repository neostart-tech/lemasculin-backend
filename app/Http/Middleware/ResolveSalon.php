<?php

namespace App\Http\Middleware;

use App\Models\Salon;
use App\Services\CurrentSalon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class ResolveSalon
{
    public function __construct(private readonly CurrentSalon $currentSalon)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Permet de déployer le code avant ou pendant la migration sans casser
        // les routes existantes. Tant que la table n'existe pas, aucun nouveau
        // comportement n'est appliqué.
        if (!Schema::hasTable('salons')) {
            return $next($request);
        }

        $salon = $this->resolveSalon($request);

        // La migration crée toujours un salon historique. Cette garde protège
        // néanmoins l'application en cas de suppression manuelle des données.
        if ($salon) {
            $this->currentSalon->set($salon);
            $request->attributes->set('salon', $salon);
            $request->attributes->set('salon_id', $salon->getKey());
        }

        return $next($request);
    }

    private function resolveSalon(Request $request): ?Salon
    {
        $headerName = (string) config('salons.header', 'X-Salon-Slug');
        $requestedSlug = trim((string) $request->header($headerName));

        if ($requestedSlug !== '') {
            $salon = Salon::query()
                ->where('slug', $requestedSlug)
                ->where('is_active', true)
                ->first();

            if ($salon) {
                return $salon;
            }
        }

        $host = strtolower($request->getHost());
        if ($host !== '') {
            $salon = Salon::query()
                ->whereRaw('LOWER(domain) = ?', [$host])
                ->where('is_active', true)
                ->first();

            if ($salon) {
                return $salon;
            }
        }

        $defaultSlug = (string) config('salons.default_slug', 'le-masculin');

        return Salon::query()
            ->where('slug', $defaultSlug)
            ->where('is_active', true)
            ->first()
            ?? Salon::query()->where('is_default', true)->where('is_active', true)->first()
            ?? Salon::query()->where('is_active', true)->orderBy('id')->first();
    }
}
