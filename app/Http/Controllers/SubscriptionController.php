<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\CurrentSalon;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SubscriptionController extends Controller
{
    public function __construct(private readonly CurrentSalon $currentSalon)
    {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $query = Subscription::query()
            ->where('salon_id', $salon->id)
            ->with(['client', 'plan']);

        if ($request->status) {
            $query->where('status', $request->status);
        }

        return $query->paginate(15);
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $request->validate([
            'client_id' => 'required|exists:clients,id',
            'subscription_plan_id' => 'required|exists:subscription_plans,id',
            'start_date' => 'required|date',
        ]);

        $client = Client::query()
            ->where('salon_id', $salon->id)
            ->find($request->client_id);

        if (!$client) {
            throw ValidationException::withMessages([
                'client_id' => ['The selected client is invalid.'],
            ]);
        }

        $plan = SubscriptionPlan::findOrFail($request->subscription_plan_id);

        $subscription = Subscription::create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'subscription_plan_id' => $plan->id,
            'start_date' => $request->start_date,
            'end_date' => Carbon::parse($request->start_date)->addDays($plan->duration_days),
            'remaining_uses' => $plan->max_uses,
            'status' => 'active',
        ]);

        return response()->json($subscription, 201);
    }

    public function cancel(Request $request, Subscription $subscription)
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $subscription->salon_id === (int) $salon->id, 404);

        $subscription->update(['status' => 'cancelled']);
        return response()->json($subscription);
    }
}
