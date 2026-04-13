<?php

namespace App\Http\Controllers;

use App\Models\Referral;
use App\Models\Client;
use App\Services\ReferralService;
use Illuminate\Http\Request;

class ReferralController extends Controller
{
    private $referralService;

    public function __construct(ReferralService $referralService)
    {
        $this->referralService = $referralService;
    }

    /**
     * Display a listing of client referrals.
     */
    public function index()
    {
        return Referral::with(['referrer', 'referree'])->orderByDesc('created_at')->paginate(15);
    }

    /**
     * Create a new referral entry.
     */
    public function store(Request $request)
    {
        $request->validate([
            'referrer_id' => 'required|exists:clients,id',
            'referree_id' => 'nullable|exists:clients,id',
            'code' => 'required|string|unique:referrals,code',
            'points_awarded' => 'sometimes|integer|min:0'
        ]);

        $referral = Referral::create($request->all());
        return response()->json($referral, 201);
    }

    /**
     * Convert/complete a referral case.
     */
    public function convert(Referral $referral)
    {
        $referral = $this->referralService->convertReferral($referral->id);
        return response()->json($referral);
    }
}
