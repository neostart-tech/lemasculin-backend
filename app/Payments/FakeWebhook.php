<?php

namespace App\Payments;

use App\Http\Controllers\Payments\WebhookController;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/** Envoie au vrai point d'entrée du webhook une notification signée (page de simulation, commande artisan). */
class FakeWebhook
{
    public static function send(string $reference, string $status): ?JsonResponse
    {
        $payment = Payment::where('reference', $reference)->first();
        if (! $payment) {
            return null;
        }
        $body = json_encode(['reference' => $reference, 'status' => $status, 'amount' => (int) $payment->amount]);
        $request = Request::create('/api/webhooks/payments/fake', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => FakeProvider::sign($body),
        ], $body);

        return app()->call([app(WebhookController::class), 'handle'], ['request' => $request, 'driver' => 'fake']);
    }
}
