<?php

namespace App\Payments;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Faux prestataire pour le développement et les tests : aucun argent ne circule. */
class FakeProvider implements PaymentProvider
{
    public function name(): string
    {
        return 'fake';
    }

    public function initiate(Order $order, string $method): PaymentInit
    {
        $reference = 'FAKE-'.strtoupper(Str::random(16));
        $mode = config('payments.fake.mode', 'manual');
        $immediate = match ($mode) {
            'success' => 'succeeded',
            'failure' => 'failed',
            default => null,
        };
        $url = $immediate ? null : rtrim((string) config('payments.fake.public_url'), '/').'/api/dev/payments/'.$reference;

        return new PaymentInit($reference, $url, $immediate);
    }

    public function verifyWebhook(Request $request): ?PaymentEvent
    {
        $secret = (string) config('payments.fake.secret');
        $signature = (string) $request->header('X-Signature', '');
        if ($secret === '' || $signature === '' || ! hash_equals(self::sign($request->getContent(), $secret), strtolower($signature))) {
            return null;
        }
        $data = json_decode($request->getContent(), true);
        if (! is_array($data) || ! is_string($data['reference'] ?? null) || ! in_array($data['status'] ?? null, ['succeeded', 'failed'], true)) {
            return null;
        }

        return new PaymentEvent($data['reference'], $data['status'], $data, isset($data['amount']) ? (int) $data['amount'] : null);
    }

    public static function sign(string $body, ?string $secret = null): string
    {
        return hash_hmac('sha256', $body, $secret ?? (string) config('payments.fake.secret'));
    }
}
