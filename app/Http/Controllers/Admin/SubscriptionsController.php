<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Package;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use App\Support\Api;
use App\Support\Fcfa;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SubscriptionsController extends Controller
{
    public function __construct(private SubscriptionService $subs) {}

    /** Gérant : tout. Employé : seulement les abonnements EN COURS d'un client (client_id obligatoire), sans montant. */
    public function index(Request $request): JsonResponse
    {
        $isAdmin = $request->user()->isAdmin();
        if (! $isAdmin && ! is_numeric($request->query('client_id'))) {
            abort(403, 'Seul le gérant peut voir la liste des abonnements.');
        }
        $today = SubscriptionService::today();
        $used = '(select count(distinct visited_on) from visits where visits.subscription_id = subscriptions.id)';
        $q = Subscription::query()->with('client:id,name,phone');

        $active = fn ($b) => $b->whereNull('cancelled_on')->where('ends_on', '>=', $today)->whereRaw("sessions_total > $used");
        $status = $isAdmin ? $request->query('status') : 'active';
        if ($status === 'active') {
            $active($q);
        } elseif ($status === 'ended') {
            $q->where(fn ($b) => $b->whereNotNull('cancelled_on')->orWhere('ends_on', '<', $today)->orWhereRaw("sessions_total <= $used"));
        }
        if (is_numeric($request->query('client_id'))) {
            $q->where('client_id', (int) $request->query('client_id'));
        }
        if ($isAdmin) {
            foreach (['sold_from' => '>=', 'sold_to' => '<='] as $k => $op) {
                $v = $request->query($k);
                if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    $q->where('sold_on', $op, $v);
                }
            }
        }
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $digits = preg_replace('/\D/', '', $search);
            $q->where(function ($w) use ($search, $digits) {
                $w->where('package_name', 'like', Api::like($search))
                    ->orWhereHas('client', function ($c) use ($search, $digits) {
                        $c->where('name', 'like', Api::like($search));
                        if (strlen($digits) >= 3) {
                            $c->orWhere('phone', 'like', Api::like($digits));
                        }
                    });
            });
        }
        $total = $isAdmin ? Api::money((clone $q)->sum('amount')) : null;
        $q->orderByDesc('sold_on')->orderByDesc('id');

        $per = max(1, min(100, (int) $request->query('per_page', 10)));
        $page = $q->paginate($per, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return response()->json([
            'data' => $this->subs->serializeMany($page->getCollection(), $isAdmin),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'total_amount' => $total],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->subs->serialize(Subscription::findOrFail($id), true));
    }

    public function store(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'client_id' => ['required', 'integer'],
            'package_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'client_id.required' => 'Choisissez le client. S’il n’a pas de fiche, créez-la d’abord.', 'package_id.required' => 'Choisissez le forfait.',
            'starts_on.required' => 'Choisissez le premier jour valable.', 'starts_on.date_format' => 'Cette date n’est pas valide.',
            'amount.required' => 'Indiquez le montant payé. Mettez 0 si l’abonnement est offert.', 'note.max' => 'La note est trop longue (500 caractères au maximum).',
        ]);
        [$y, $m, $day] = array_map('intval', explode('-', $d['starts_on']));
        if (! checkdate($m, $day, $y)) {
            throw ValidationException::withMessages(['starts_on' => ['Cette date n’est pas valide.']]);
        }
        if ($d['starts_on'] > SubscriptionService::today()) {
            throw ValidationException::withMessages(['starts_on' => ['L’abonnement ne peut pas commencer dans le futur.']]);
        }
        $amount = Fcfa::parse($d['amount']);
        if ($amount === null) {
            throw ValidationException::withMessages(['amount' => ['Le montant doit être un nombre entier, sans virgule. Exemple : 45000.']]);
        }
        if ($amount > Fcfa::MAX) {
            throw ValidationException::withMessages(['amount' => ['Ce montant est trop grand. Vérifiez-le.']]);
        }
        $client = Client::find($d['client_id']) ?? throw ValidationException::withMessages(['client_id' => ['Ce client n’existe plus.']]);
        $package = Package::find($d['package_id']) ?? throw ValidationException::withMessages(['package_id' => ['Ce forfait n’existe plus. Choisissez-en un autre.']]);
        if (! $package->is_active) {
            throw ValidationException::withMessages(['package_id' => ['Ce forfait n’est plus proposé à la vente.']]);
        }
        $note = isset($d['note']) && trim($d['note']) !== '' ? trim($d['note']) : null;
        $sub = $this->subs->sell($client, $package, $d['starts_on'], $amount, $note);

        return response()->json($this->subs->serialize($sub, true), 201);
    }

    /** Change la note. */
    public function update(Request $request, int $id): JsonResponse
    {
        $sub = Subscription::findOrFail($id);
        $d = Fr::validate($request, ['note' => ['present', 'nullable', 'string', 'max:500']], [
            'note.max' => 'La note est trop longue (500 caractères au maximum).', 'note.present' => 'La note est obligatoire.',
        ]);
        $note = trim((string) ($d['note'] ?? ''));
        $sub->update(['note' => $note === '' ? null : $note]);

        return response()->json($this->subs->serialize($sub->fresh(), true));
    }

    public function cancel(int $id): JsonResponse
    {
        $sub = Subscription::findOrFail($id);
        if ($sub->cancelled_on) {
            abort(409, 'Cet abonnement est déjà annulé.');
        }
        $sub->update(['cancelled_on' => SubscriptionService::today()]);

        return response()->json($this->subs->serialize($sub->fresh(), true));
    }
}
