<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Admin\ReservationController;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Reservation;
use App\Models\SiteSetting;
use App\Services\ClientStats;
use App\Services\InvoiceService;
use App\Services\ReferralService;
use App\Services\SubscriptionService;
use App\Support\Api;
use Illuminate\Http\Request;

/** « Mon espace » : tout ce que le client connecté voit, en un appel. Aucune donnée interne (notes, équipe, montants d'abonnement). */
class OverviewController extends Controller
{
    public function show(Request $request, SubscriptionService $subs, ReferralService $referral, InvoiceService $invoices)
    {
        $user = $request->user();
        $client = $user->client_id ? Client::find($user->client_id) : null;

        $reservations = Reservation::query()
            ->where(function ($q) use ($user, $client) {
                $q->where('user_id', $user->id);
                if ($client) {
                    $q->orWhere('tel', Api::phone($client->phone));
                }
            })
            ->orderByDesc('scheduled_at')->limit(100)->get()
            ->map(function (Reservation $r) {
                $row = ReservationController::present($r);
                unset($row['note'], $row['staff_id'], $row['staff_name']); // note interne et équipe : jamais montrées au client

                return $row;
            })->all();

        $badge = SiteSetting::find('client_badges')?->value;

        return response()->json([
            'profile' => [
                'id' => $user->id, 'name' => $user->name, 'email' => (string) $user->email, 'phone' => (string) $user->phone,
                'client_id' => $client?->id, 'created_at' => Api::iso($user->created_at),
            ],
            'visits_count' => $client ? ClientStats::visitsCount($client->id) : 0,
            'badge_settings' => $badge ? ['loyal_min_visits' => (int) $badge['loyal_min_visits'], 'vip_min_visits' => (int) $badge['vip_min_visits']] : null,
            'reservations' => $reservations,
            'subscriptions' => $client ? $subs->forClient($client->id, false) : [],
            'invoices' => $client ? $invoices->forClient($client->id) : [],
            'referral' => $client ? $referral->forClient($client, false) : null,
        ]);
    }

    /** Une facture du client connecté ; celle d'un autre = 404 (jamais 403 : on ne révèle pas qu'elle existe). */
    public function invoice(Request $request, int $id, InvoiceService $invoices)
    {
        $clientId = $request->user()->client_id;
        $invoice = $clientId ? Invoice::where('client_id', $clientId)->where('status', '!=', 'cancelled')->find($id) : null;
        abort_if(! $invoice, 404);

        return response()->json($invoices->serialize($invoice));
    }
}
