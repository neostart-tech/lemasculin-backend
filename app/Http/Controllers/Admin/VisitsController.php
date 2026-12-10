<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Visit;
use App\Services\SubscriptionService;
use App\Services\VisitService;
use App\Support\Api;
use App\Support\Fcfa;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VisitsController extends Controller
{
    public function __construct(private VisitService $visits) {}

    public function index(Request $request): JsonResponse
    {
        $isAdmin = $request->user()->isAdmin();
        $today = SubscriptionService::today();
        // Compte employé : seulement le jour en cours, quoi qu'on demande.
        $from = $isAdmin ? $request->query('from') : $today;
        $to = $isAdmin ? $request->query('to') : $today;

        $q = Visit::query()->with('client:id,name,phone');
        $q->when($this->day($from), fn ($b, $d) => $b->where('visited_on', '>=', $d));
        $q->when($this->day($to), fn ($b, $d) => $b->where('visited_on', '<=', $d));
        foreach (['client_id', 'staff_id', 'service_id', 'reservation_id', 'subscription_id'] as $k) {
            if (is_numeric($request->query($k))) {
                $q->where($k, (int) $request->query($k));
            }
        }
        // Total des montants sur TOUS les résultats filtrés (pas seulement la page).
        $total = (int) (clone $q)->sum('amount');
        $dir = $request->query('order') === 'asc' ? 'asc' : 'desc';
        $q->orderBy('visited_on', $dir)->orderBy('id', $dir);

        return response()->json(Api::paginate($q, $request, fn ($v) => $this->visits->serialize($v), ['total_amount' => (string) $total], 10, 100));
    }

    public function store(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'client_id' => ['required', 'integer'],
            'service_id' => ['required', 'integer'],
            'staff_id' => ['nullable', 'integer'],
            'amount' => ['required'],
            'date' => ['required', 'date_format:Y-m-d'],
            'reservation_id' => ['nullable', 'integer'],
            'subscription_id' => ['nullable', 'integer'],
            'referral_tier_id' => ['nullable', 'integer'],
            'payment_method' => ['nullable', Rule::in(['mixx', 'moov', 'xpress', 'card', 'cash'])],
        ], [
            'client_id.required' => 'Choisissez le client, ou créez-le.', 'service_id.required' => 'Choisissez le soin.',
            'amount.required' => 'Indiquez le montant. Mettez 0 si le soin est offert.', 'date.required' => 'Choisissez la date.',
            'date.date_format' => 'Cette date n’est pas valide.',
        ]);
        $amount = Fcfa::parse($d['amount']);
        if ($amount === null) {
            throw ValidationException::withMessages(['amount' => ['Le montant doit être un nombre entier, sans virgule. Exemple : 15000.']]);
        }
        if ($amount > Fcfa::MAX) {
            throw ValidationException::withMessages(['amount' => ['Ce montant est trop grand. Vérifiez-le.']]);
        }
        $d['amount'] = $amount;
        if (! $this->day($d['date'])) {
            throw ValidationException::withMessages(['date' => ['Cette date n’est pas valide.']]);
        }

        $visit = $this->visits->create($request->user(), $d);

        return response()->json($this->visits->serialize($visit), 201);
    }

    public function destroy(int $id): JsonResponse
    {
        Visit::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private function day($v): ?string
    {
        if (! is_string($v) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return substr($v, 0, 10);
    }
}
