<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Services\PackageService;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;

class PublicPackagesController extends Controller
{
    /** Forfaits en vente ET affichés sur le site. */
    public function packages(PackageService $packages): JsonResponse
    {
        $rows = Package::with('services:id,name')->where('is_active', true)->where('show_on_site', true)->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn ($p) => $packages->serializePublic($p))->all()]);
    }

    /** Le Club : seuils des badges et paliers de parrainage (aucune donnée personnelle). */
    public function club(ReferralService $referral): JsonResponse
    {
        return response()->json([
            'badges' => SettingsController::badges(),
            'referral_tiers' => $referral->tiers()->map(fn ($t) => ['referrals_required' => (int) $t->referrals_required, 'kind' => $t->kind, 'value' => (int) $t->value])->all(),
        ]);
    }
}
