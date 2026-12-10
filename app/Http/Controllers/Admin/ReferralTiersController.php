<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReferralTier;
use App\Services\ReferralService;
use App\Support\Fcfa;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReferralTiersController extends Controller
{
    public function __construct(private ReferralService $referral) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->referral->tiers()->map(fn ($t) => $this->referral->serializeTier($t))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $tier = ReferralTier::create($this->validated($request, null));

        return response()->json($this->referral->serializeTier($tier), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tier = ReferralTier::findOrFail($id);
        $tier->update($this->validated($request, $tier));

        return response()->json($this->referral->serializeTier($tier->fresh()));
    }

    /** Les réductions déjà accordées restent dans les passages. */
    public function destroy(int $id): JsonResponse
    {
        ReferralTier::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?ReferralTier $tier): array
    {
        $d = Fr::validate($request, [
            'referrals_required' => ['required', 'integer', 'between:1,99'],
            'kind' => ['required', Rule::in(['percent', 'amount'])],
            'value' => ['required', 'integer', 'min:1'],
        ], [
            'referrals_required.required' => 'Indiquez un nombre entier de clients (de 1 à 99).', 'referrals_required.integer' => 'Indiquez un nombre entier de clients (de 1 à 99).',
            'referrals_required.between' => 'Indiquez un nombre entier de clients (de 1 à 99).',
            'kind.required' => 'Choisissez un pourcentage ou un montant fixe.', 'kind.in' => 'Choisissez un pourcentage ou un montant fixe.',
        ]);
        $max = $d['kind'] === 'percent' ? 100 : Fcfa::MAX;
        if ($d['value'] > $max) {
            throw ValidationException::withMessages(['value' => [$d['kind'] === 'percent' ? 'Indiquez un pourcentage entier (de 1 à 100).' : 'Indiquez un montant en F CFA (nombre entier, plus grand que 0).']]);
        }
        if (ReferralTier::where('referrals_required', $d['referrals_required'])->when($tier, fn ($q) => $q->where('id', '!=', $tier->id))->exists()) {
            throw ValidationException::withMessages(['referrals_required' => ["Un palier existe déjà pour {$d['referrals_required']} clients parrainés. Modifiez-le plutôt."]]);
        }

        return $d;
    }
}
