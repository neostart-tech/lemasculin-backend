<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Referral;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReferralService
{
    public function convertReferral(int $referralId, int $salonId)
    {
        return DB::transaction(function () use ($referralId, $salonId) {
            $referral = Referral::query()
                ->lockForUpdate()
                ->findOrFail($referralId);

            if ($referral->status !== 'pending') {
                return $referral;
            }

            if (!$referral->referree_id) {
                throw ValidationException::withMessages([
                    'referree_id' => ['A referree is required before conversion.'],
                ]);
            }

            $referree = Client::query()
                ->where('salon_id', $salonId)
                ->find($referral->referree_id);

            if (!$referree) {
                throw ValidationException::withMessages([
                    'referree_id' => ['The referral cannot be converted in this salon.'],
                ]);
            }

            $referrer = Client::query()
                ->lockForUpdate()
                ->find($referral->referrer_id);

            if ($referrer) {
                $referrer->increment(
                    'loyalty_points',
                    $referral->points_awarded
                );
            }

            $referral->update([
                'status' => 'completed',
                'conversion_salon_id' => $salonId,
                'converted_at' => now(),
            ]);

            return $referral->fresh();
        });
    }
}
