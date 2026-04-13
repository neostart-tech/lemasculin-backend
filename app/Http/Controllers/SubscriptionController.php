<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    /**
     * Display a listing of client memberships.
     */
    public function index(Request $request)
    {
        $query = Subscription::with(['client', 'plan']);
        
        if ($request->status) {
            $query->where('status', $request->status);
        }

        return $query->paginate(15);
    }

    /**
     * Assign a new membership plan to a client.
     */
    public function store(Request $request)
    {
        $request->validate([
            'client_id' => 'required|exists:clients,id',
            'subscription_plan_id' => 'required|exists:subscription_plans,id',
            'start_date' => 'required|date'
        ]);

        $plan = SubscriptionPlan::findOrFail($request->subscription_plan_id);
        
        $subscription = Subscription::create([
            'client_id' => $request->client_id,
            'subscription_plan_id' => $request->subscription_plan_id,
            'start_date' => $request->start_date,
            'end_date' => \Carbon\Carbon::parse($request->start_date)->addDays($plan->duration_days),
            'remaining_uses' => $plan->max_uses,
            'status' => 'active'
        ]);

        return response()->json($subscription, 201);
    }

    /**
     * Terminate an active membership.
     */
    public function cancel(Subscription $subscription)
    {
        $subscription->update(['status' => 'cancelled']);
        return response()->json($subscription);
    }
}
