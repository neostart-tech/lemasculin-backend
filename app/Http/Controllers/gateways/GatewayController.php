<?php

namespace App\Http\Controllers\gateways;

use App\Http\Controllers\Controller;
use App\Http\Resources\GatewayResource;
use App\Models\Gateway;
use App\Services\CashPayService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class GatewayController extends Controller
{
    public function index(CashPayService $cashPay)
    {
        $lastSync = Gateway::max('updated_at');

        if (
            Gateway::count() === 0 ||
            !$lastSync ||
            Carbon::parse($lastSync)->diffInHours(now()) >= 24
        ) {
            try {
                $cashPay->syncGateways();
            } catch (Throwable $exception) {
                $hasActiveCache = Gateway::query()
                    ->where('actif', true)
                    ->exists();

                if (!$hasActiveCache) {
                    Log::warning(
                        'CashPay gateway catalog refresh failed; '
                        .'no active local cache is available.',
                        [
                            'exception' => $exception::class,
                        ]
                    );

                    return response()->json([
                        'error' => (
                            'Les moyens de paiement sont '
                            .'temporairement indisponibles.'
                        ),
                    ], 503);
                }

                Log::warning(
                    'CashPay gateway catalog refresh failed; '
                    .'serving active local cache.',
                    [
                        'exception' => $exception::class,
                    ]
                );
            }
        }

        return GatewayResource::collection(
            Gateway::where('actif', true)->get()
        );
    }
}
