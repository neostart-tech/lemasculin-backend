<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** role:admin  |  role:admin,employee  |  role:client */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = $request->user();
        if (! $user || ! $user->active) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }
        if (! in_array($user->role, $roles, true)) {
            return response()->json(['message' => "Vous n'avez pas le droit d'effectuer cette action."], 403);
        }

        return $next($request);
    }
}
