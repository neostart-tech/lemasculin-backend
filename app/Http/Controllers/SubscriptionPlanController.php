<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionPlan;
use Illuminate\Http\Request;

class SubscriptionPlanController extends Controller
{
    /**
     * Display a listing of club membership levels.
     */
    public function index()
    {
        return SubscriptionPlan::where('is_active', true)->get();
    }

    /**
     * Create a new membership plan.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:100',
            'price' => 'required|numeric|min:0',
            'duration_days' => 'required|integer|min:1'
        ]);

        $plan = SubscriptionPlan::create($request->all());
        return response()->json($plan, 201);
    }

    /**
     * Update an existing plan.
     */
    public function update(Request $request, SubscriptionPlan $subscriptionPlan)
    {
        $subscriptionPlan->update($request->all());
        return response()->json($subscriptionPlan);
    }
}
