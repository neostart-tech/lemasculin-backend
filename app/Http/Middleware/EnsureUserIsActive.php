<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        /*
         * Les tests et certains appels internes peuvent fournir à Sanctum
         * une instance User créée juste avant la requête. Si active n'a pas
         * été renseigné explicitement, MySQL applique bien sa valeur par
         * défaut à 1, mais l'instance Eloquent déjà en mémoire ne possède
         * pas encore cet attribut.
         *
         * Dans ce cas uniquement, on relit la valeur persistée en base.
         * Pour une requête Sanctum normale, active est déjà chargé et cette
         * requête supplémentaire n'est donc pas exécutée.
         */
        $attributes = $user->getAttributes();

        $isActive = array_key_exists('active', $attributes)
            ? (bool) $attributes['active']
            : (bool) $user->newQuery()
                ->whereKey($user->getKey())
                ->value('active');

        if (!$isActive) {
            /*
             * Un compte désactivé ne doit conserver aucune session active,
             * même si sa désactivation a été effectuée directement en base.
             */
            $user->tokens()->delete();

            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        return $next($request);
    }
}
