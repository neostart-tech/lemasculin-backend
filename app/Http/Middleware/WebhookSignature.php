<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class WebhookSignature
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $signature = $request->header('X-Webhook-Signature');
        if (!$signature) {
            return response()->json(['message' => 'Missing webhook signature.'], 403);
        }

        // Logic to verify signature with a secret key
        return $next($request);
    }
}
