<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ReferralTier;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Visit;
use App\Support\Api;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Création d'un passage et ses règles (abonnement, parrainage, réservation). */
class VisitService
{
    public function __construct(private SubscriptionService $subs, private ReferralService $referral) {}

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }

    public function serialize(Visit $v): array
    {
        $v->loadMissing('client');

        return [
            'id' => $v->id,
            'client_id' => $v->client_id,
            'client_name' => $v->client?->name ?? '',
            'client_phone' => (string) ($v->client?->phone ?? ''),
            'service_id' => $v->service_id,
            'service_name' => $v->service_name,
            'staff_id' => $v->staff_id,
            'staff_name' => $v->staff_name,
            'amount' => Api::money($v->amount),
            'visited_on' => Api::day($v->visited_on),
            'reservation_id' => $v->reservation_id,
            'subscription_id' => $v->subscription_id,
            'discount_amount' => $v->discount_amount ? Api::money($v->discount_amount) : null,
            'referral_tier_id' => $v->referral_tier_id,
            'payment_method' => $v->payment_method,
            'created_at' => Api::iso($v->created_at),
        ];
    }

    /**
     * $d : client_id, service_id, staff_id?, amount (int), date, reservation_id?, subscription_id?, referral_tier_id?, payment_method?
     * Un employé enregistre à son nom et pour aujourd'hui seulement.
     */
    public function create(User $actor, array $d): Visit
    {
        $isAdmin = $actor->isAdmin();
        $today = SubscriptionService::today();
        if ($d['date'] > $today) {
            $this->fail('date', 'Un passage ne peut pas être dans le futur.');
        }
        if (! $isAdmin && $d['date'] !== $today) {
            $this->fail('date', 'Vous ne pouvez enregistrer que les passages d’aujourd’hui.');
        }

        return DB::transaction(function () use ($actor, $d, $isAdmin) {
            // Verrou sur le client : deux passages simultanés ne peuvent pas utiliser deux fois la même réduction ou séance.
            $client = Client::whereKey($d['client_id'])->lockForUpdate()->first() ?? $this->fail('client_id', 'Ce client n’existe plus.');
            $service = Service::find($d['service_id']) ?? $this->fail('service_id', 'Ce soin n’existe plus. Choisissez-en un autre.');

            if ($isAdmin) {
                $staff = ! empty($d['staff_id']) ? User::whereIn('role', ['admin', 'employee'])->find($d['staff_id']) : null;
                $staff ?? $this->fail('staff_id', 'Cet employé n’existe plus.');
            } else {
                $staff = $actor;
            }

            $reservation = null;
            if (! empty($d['reservation_id'])) {
                $reservation = Reservation::find($d['reservation_id']) ?? $this->fail('reservation_id', 'Ce rendez-vous n’existe plus.');
            }

            $price = (int) $d['amount'];
            $amount = $price;
            $subscription = null;
            $discount = null;
            $tier = null;

            if (! empty($d['subscription_id'])) {
                $subscription = Subscription::whereKey($d['subscription_id'])->lockForUpdate()->first();
                if (! $subscription || $subscription->client_id !== $client->id) {
                    $this->fail('subscription_id', 'Cet abonnement n’existe pas pour ce client.');
                }
                if ($subscription->cancelled_on) {
                    $this->fail('subscription_id', 'Cet abonnement est annulé.');
                }
                if ($d['date'] < Api::day($subscription->starts_on) || $d['date'] > Api::day($subscription->ends_on)) {
                    $this->fail('subscription_id', 'Cet abonnement n’est pas valable à la date du passage.');
                }
                if (! collect($subscription->services ?? [])->contains(fn ($s) => (int) ($s['id'] ?? 0) === $service->id)) {
                    $this->fail('subscription_id', 'Ce soin n’est pas couvert par cet abonnement.');
                }
                $used = $this->subs->usedOn($subscription->id);
                if (! in_array($d['date'], $used, true) && count($used) >= $subscription->sessions_total) {
                    $this->fail('subscription_id', 'Toutes les séances de cet abonnement sont utilisées.');
                }
                $amount = 0; // séance déjà payée
            }

            if (! empty($d['referral_tier_id'])) {
                if ($subscription) {
                    $this->fail('referral_tier_id', 'La réduction de parrainage ne se cumule pas avec une séance d’abonnement.');
                }
                $tier = ReferralTier::find($d['referral_tier_id']) ?? $this->fail('referral_tier_id', 'Ce palier n’existe plus.');
                $status = $this->referral->rewardStatus($client->id, $tier);
                if ($status === 'locked') {
                    $this->fail('referral_tier_id', 'Ce client n’a pas encore droit à cette réduction.');
                }
                if ($status === 'used') {
                    $this->fail('referral_tier_id', 'Cette réduction a déjà été utilisée.');
                }
                if ($price <= 0) {
                    $this->fail('amount', 'Indiquez le prix du soin pour appliquer la réduction.');
                }
                $discount = $this->referral->computeDiscount($price, $tier);
                $amount = $price - $discount; // le passage stocke le net
            }

            $visit = Visit::create([
                'client_id' => $client->id,
                'service_id' => $service->id,
                'service_name' => $service->name,
                'staff_id' => $staff->id,
                'staff_name' => $staff->name,
                'amount' => $amount,
                'visited_on' => $d['date'],
                'reservation_id' => $reservation?->id,
                'subscription_id' => $subscription?->id,
                'discount_amount' => $discount,
                'referral_tier_id' => $tier?->id,
                'payment_method' => $subscription ? null : ($d['payment_method'] ?? null),
            ]);

            $reservation?->update(['status' => 'completed']);

            return $visit;
        });
    }
}
