<?php

namespace App\Services;

use App\Models\Referral;
use App\Models\Client;
use Illuminate\Support\Str;

class ReferralService
{
    /**
     * Allocate points or apply benefits for a completed referral.
     */
    public function convertReferral($referralId)
    {
        $referral = Referral::findOrFail($referralId);
        if ($referral->status === 'pending') {
            $referrer = Client::find($referral->referrer_id);
            if ($referrer) {
                $referrer->increment('loyalty_points', $referral->points_awarded);
            }
            $referral->update(['status' => 'completed', 'converted_at' => now()]);
        }
        return $referral;
    }
}
