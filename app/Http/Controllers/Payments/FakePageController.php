<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Payments\FakeWebhook;
use Illuminate\Http\Request;

/** Page de simulation du prestataire (développement seulement : config payments.fake_pages). */
class FakePageController extends Controller
{
    public function show(string $reference)
    {
        $this->guard();
        $p = Payment::with('order')->where('reference', $reference)->where('provider', 'fake')->firstOrFail();
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $action = url('/api/dev/payments/'.rawurlencode($reference));
        $html = '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>Paiement simulé</title><body style="font-family:sans-serif;max-width:28rem;margin:3rem auto;padding:0 1rem">'
            .'<h1>Paiement simulé</h1><p>Commande <strong>'.$e($p->order->number).'</strong> — '.$e(number_format((int) $p->amount, 0, ',', ' ')).' FCFA</p>'
            .'<p>État : '.$e($p->status).'</p>'
            .'<form method="post" action="'.$e($action).'" style="display:flex;gap:1rem">'
            .'<button name="outcome" value="success" style="padding:.7rem 1.2rem">Payer</button>'
            .'<button name="outcome" value="failure" style="padding:.7rem 1.2rem">Échec</button></form>'
            .'<p style="color:#666;font-size:.85rem">Page de développement : aucun argent ne circule.</p></body></html>';

        return response($html)->header('Content-Type', 'text/html; charset=utf-8');
    }

    public function settle(Request $request, string $reference)
    {
        $this->guard();
        $outcome = $request->input('outcome') === 'success' ? 'succeeded' : 'failed';
        $p = Payment::where('reference', $reference)->where('provider', 'fake')->firstOrFail();
        FakeWebhook::send($reference, $outcome);

        return redirect()->away(rtrim((string) config('payments.fake.return_url'), '/').'/mon-espace/commandes/'.$p->order_id.'?paiement=retour', 303);
    }

    private function guard(): void
    {
        abort_unless(config('payments.fake_pages'), 404);
    }
}
