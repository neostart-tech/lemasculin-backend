<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Payments\PaymentManager;
use App\Services\OrderPayments;
use Illuminate\Http\Request;

/** Seule porte par laquelle un paiement est confirmé : notification signée du prestataire. */
class WebhookController extends Controller
{
    public function handle(Request $request, PaymentManager $manager, OrderPayments $payments, string $driver)
    {
        if (! $manager->has($driver)) {
            return response()->json(['message' => 'Introuvable.'], 404);
        }
        $event = $manager->driver($driver)->verifyWebhook($request);
        if (! $event) {
            return response()->json(['message' => 'Signature invalide.'], 401);
        }
        $result = $payments->apply($event);

        return response()->json(['status' => $result], $result === 'amount_mismatch' ? 422 : 200);
    }
}
