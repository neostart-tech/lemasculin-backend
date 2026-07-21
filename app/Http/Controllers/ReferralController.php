<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Referral;
use App\Services\CurrentSalon;
use App\Services\ReferralService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ReferralController extends Controller
{
    public function __construct(
        private readonly ReferralService $referralService,
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return Referral::query()
            ->where(function ($query) use ($salon) {
                $query->where('origin_salon_id', $salon->id)
                    ->orWhere('conversion_salon_id', $salon->id);
            })
            ->with([
                'referrer' => fn ($query) => $query
                    ->where('salon_id', $salon->id),
                'referree' => fn ($query) => $query
                    ->where('salon_id', $salon->id),
            ])
            ->orderByDesc('created_at')
            ->paginate(15);
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'referrer_id' => 'required|integer|exists:clients,id',
            'referree_id' => 'nullable|integer|exists:clients,id',
            'code' => 'required|string',
            'points_awarded' => 'sometimes|integer|min:0',
            'notes' => 'nullable|string',
        ]);

        $referrer = Client::findOrFail($validated['referrer_id']);

        if (isset($validated['referree_id'])) {
            $referree = Client::query()
                ->where('salon_id', $salon->id)
                ->find($validated['referree_id']);

            if (!$referree) {
                throw ValidationException::withMessages([
                    'referree_id' => ['The selected referree is invalid.'],
                ]);
            }
        }

        $existingReferral = Referral::query()
            ->where('code', $validated['code'])
            ->where('status', 'pending')
            ->first();

        if ($existingReferral) {
            if ((int) $existingReferral->referrer_id !== (int) $referrer->id) {
                throw ValidationException::withMessages([
                    'code' => ['The referral code is already in use.'],
                ]);
            }

            if (
                isset($referree)
                && $existingReferral->referree_id
                && (int) $existingReferral->referree_id !== (int) $referree->id
            ) {
                throw ValidationException::withMessages([
                    'code' => ['The referral code has already been assigned.'],
                ]);
            }

            $existingReferral->update([
                'referree_id' => $referree->id ?? $existingReferral->referree_id,
                'conversion_salon_id' => isset($referree)
                    ? $salon->id
                    : $existingReferral->conversion_salon_id,
                'points_awarded' => $validated['points_awarded']
                    ?? $existingReferral->points_awarded,
                'notes' => $validated['notes']
                    ?? $existingReferral->notes,
            ]);

            return response()->json($existingReferral->fresh(), 201);
        }

        if ((int) $referrer->salon_id !== (int) $salon->id) {
            throw ValidationException::withMessages([
                'referrer_id' => ['The selected referrer is invalid.'],
            ]);
        }

        $referral = Referral::create([
            'origin_salon_id' => $salon->id,
            'conversion_salon_id' => isset($referree) ? $salon->id : null,
            'referrer_id' => $referrer->id,
            'referree_id' => $referree->id ?? null,
            'code' => $validated['code'],
            'points_awarded' => $validated['points_awarded'] ?? 0,
            'notes' => $validated['notes'] ?? null,
        ]);

        return response()->json($referral, 201);
    }

    public function convert(Request $request, Referral $referral)
    {
        $salon = $this->currentSalon->forRequest($request);

        $referral = $this->referralService->convertReferral(
            $referral->id,
            $salon->id
        );

        return response()->json($referral);
    }
}
