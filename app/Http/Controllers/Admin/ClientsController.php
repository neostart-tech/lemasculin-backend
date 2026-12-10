<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\AccountService;
use App\Services\ClientStats;
use App\Services\ReferralService;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ClientsController extends Controller
{
    public function __construct(private ReferralService $referral) {}

    public function index(Request $request): JsonResponse
    {
        $isAdmin = $request->user()->isAdmin();
        $q = ClientStats::query();

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $digits = preg_replace('/\D/', '', $search);
            if (str_starts_with($digits, '228') && strlen($digits) > 8) {
                $digits = substr($digits, 3);
            }
            $q->where(function ($w) use ($search, $digits) {
                $w->where('clients.name', 'like', Api::like($search));
                if (strlen($digits) >= 3) {
                    $w->orWhere('clients.phone', 'like', Api::like($digits));
                }
            });
        }
        $count = '(select count(*) from visits where visits.client_id = clients.id)';
        if ($request->query('visits_min') !== null && is_numeric($request->query('visits_min'))) {
            $q->whereRaw("$count >= ?", [(int) $request->query('visits_min')]);
        }
        if ($request->query('visits_max') !== null && is_numeric($request->query('visits_max'))) {
            $q->whereRaw("$count <= ?", [(int) $request->query('visits_max')]);
        }
        if ($request->query('staff_id') !== null && is_numeric($request->query('staff_id'))) {
            $q->where('clients.staff_id', (int) $request->query('staff_id'));
        }

        // Seul le gérant peut classer par passages, montants ou date.
        $sort = $isAdmin ? $request->query('sort', 'name') : 'name';
        match ($sort) {
            'visits' => $q->orderByDesc('visits_count'),
            'spent' => $q->orderByDesc('spent_sum'),
            'recent' => $q->orderByRaw('last_visit is null')->orderByDesc('last_visit'),
            default => null,
        };
        $q->orderByRaw('lower(clients.name)')->orderBy('clients.id');

        return response()->json(Api::paginate($q, $request, fn ($c) => ClientStats::serialize($c, $isAdmin), [], 10, 100));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $client = ClientStats::find($id) ?? abort(404, 'Ce client n’existe pas ou a été supprimé.');

        return response()->json(ClientStats::serialize($client, $request->user()->isAdmin()));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->validated($request, null);
        $this->checkStaff($d['staff_id'] ?? null);
        if (! empty($d['referrer_id'])) {
            $this->referral->assertValidReferrer((int) $d['referrer_id'], null);
        }
        $client = Client::create([
            'name' => $d['name'], 'phone' => $d['phone'], 'note' => $d['note'] ?? null,
            'staff_id' => $d['staff_id'] ?? null, 'referrer_id' => $d['referrer_id'] ?? null,
        ]);

        return response()->json(ClientStats::serialize(ClientStats::find($client->id), $request->user()->isAdmin()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $client = Client::findOrFail($id);
        $actor = $request->user();
        $d = $this->validated($request, $client);
        $fill = [];
        foreach (['name', 'phone'] as $k) {
            if (array_key_exists($k, $d)) {
                $fill[$k] = $d[$k];
            }
        }
        if (array_key_exists('note', $d)) {
            $fill['note'] = $d['note']; // vide = effacée
        }

        if (array_key_exists('referrer_id', $d) && $d['referrer_id'] !== $client->referrer_id) {
            if (! $this->referral->canChangeReferrer($client, $actor)) {
                abort(403, 'Seul le gérant peut changer le parrain d’un client déjà venu.');
            }
            if ($d['referrer_id'] !== null) {
                $this->referral->assertValidReferrer((int) $d['referrer_id'], $client->id);
            }
            $fill['referrer_id'] = $d['referrer_id'];
        }
        if (array_key_exists('staff_id', $d) && $d['staff_id'] !== $client->staff_id) {
            if (! $actor->isAdmin()) {
                abort(403, 'Seul le gérant peut changer le coiffeur référent.');
            }
            $this->checkStaff($d['staff_id']);
            $fill['staff_id'] = $d['staff_id'];
        }
        $client->update($fill);

        return response()->json(ClientStats::serialize(ClientStats::find($client->id), $actor->isAdmin()));
    }

    /** ClientReferral calculé côté serveur. */
    public function referral(Request $request, int $id): JsonResponse
    {
        $client = Client::findOrFail($id);

        return response()->json($this->referral->forClient($client, $this->referral->canChangeReferrer($client, $request->user())));
    }

    /** {linked, pending} : comptes en ligne (gérant). */
    public function accounts(int $id, AccountService $accounts): JsonResponse
    {
        return response()->json($accounts->forClient(Client::findOrFail($id)));
    }

    private function checkStaff(?int $staffId): void
    {
        if ($staffId && ! User::whereIn('role', ['admin', 'employee'])->whereKey($staffId)->exists()) {
            throw ValidationException::withMessages(['staff_id' => ['Ce coiffeur n’existe plus. Choisissez-en un autre.']]);
        }
    }

    private function validated(Request $request, ?Client $client): array
    {
        $isNew = $client === null;
        if ($request->has('phone')) {
            $request->merge(['phone' => Api::phone((string) $request->input('phone'))]);
        }
        foreach (['name', 'note'] as $k) {
            if ($request->has($k) && is_string($request->input($k))) {
                $request->merge([$k => trim($request->input($k))]);
            }
        }
        $p = $isNew ? 'required' : 'sometimes';
        $d = Fr::validate($request, [
            'name' => [$p, 'string', 'min:2', 'max:100'],
            'phone' => [$p, 'string', 'regex:/^\d{8,15}$/'],
            'note' => ['nullable', 'string', 'max:500'],
            'referrer_id' => ['nullable', 'integer'],
            'staff_id' => ['nullable', 'integer'],
        ], [
            'name.required' => 'Indiquez le nom du client.', 'name.min' => 'Ce nom est trop court.', 'name.max' => 'Ce nom est trop long (100 caractères au maximum).',
            'phone.required' => 'Indiquez un numéro de téléphone.', 'phone.regex' => 'Ce numéro n’est pas valide. Exemple : +228 90 00 00 00.',
            'note.max' => 'La note est trop longue (500 caractères au maximum).',
        ]);
        if (array_key_exists('note', $d) && $d['note'] === '') {
            $d['note'] = null;
        }
        if (isset($d['phone'])) {
            $twin = Client::where('phone', $d['phone'])->when($client, fn ($q) => $q->where('id', '!=', $client->id))->first();
            if ($twin) {
                throw ValidationException::withMessages(['phone' => ["Une fiche existe déjà avec ce numéro : {$twin->name}."]]);
            }
        }

        return $d;
    }
}
