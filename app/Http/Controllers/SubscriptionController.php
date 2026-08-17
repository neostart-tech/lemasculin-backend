<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\CurrentSalon;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $query = Subscription::query()
            ->where('salon_id', $salon->id)
            ->with(['client', 'plan']);

        if ($request->status) {
            $query->where(
                'status',
                $request->status
            );
        }

        return $query->paginate(15);
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'client_id' => [
                'required',
                'integer',
                Rule::exists(
                    'clients',
                    'id'
                )->where(
                    'salon_id',
                    $salon->id
                ),
            ],
            'subscription_plan_id' => [
                'required',
                'integer',
                Rule::exists(
                    'subscription_plans',
                    'id'
                )->where(
                    'salon_id',
                    $salon->id
                ),
            ],
            'start_date' => [
                'required',
                'date',
            ],
        ]);

        $client = Client::query()
            ->where('salon_id', $salon->id)
            ->findOrFail(
                $validated['client_id']
            );

        $plan = SubscriptionPlan::query()
            ->where('salon_id', $salon->id)
            ->findOrFail(
                $validated['subscription_plan_id']
            );

        $subscription = Subscription::query()->create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'subscription_plan_id' => $plan->id,
            'start_date' => $validated['start_date'],
            'end_date' => Carbon::parse(
                $validated['start_date']
            )->addDays($plan->duration_days),
            'remaining_uses' => $plan->max_uses,
            'status' => 'active',
        ]);

        return response()->json($subscription, 201);
    }

    public function show(
        Request $request,
        Subscription $subscription
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $subscription->salon_id
                === (int) $salon->id,
            404
        );

        return response()->json(
            $subscription->load([
                'client',
                'plan',
            ])
        );
    }

    public function update(
        Request $request,
        Subscription $subscription
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $subscription->salon_id
                === (int) $salon->id,
            404
        );

        $validated = $request->validate([
            'subscription_plan_id' => [
                'sometimes',
                'integer',
                Rule::exists(
                    'subscription_plans',
                    'id'
                )->where(
                    'salon_id',
                    $salon->id
                ),
            ],
            'start_date' => [
                'sometimes',
                'date',
            ],
            'end_date' => [
                'sometimes',
                'date',
            ],
            'remaining_uses' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
            ],
            'status' => [
                'sometimes',
                'string',
                'in:active,expired,cancelled,pending',
            ],
        ]);

        $subscription->update($validated);

        return response()->json(
            $subscription->fresh()
        );
    }

    public function destroy(
        Request $request,
        Subscription $subscription
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $subscription->salon_id
                === (int) $salon->id,
            404
        );

        $subscription->delete();

        return response()->json(null, 204);
    }

    public function cancel(
        Request $request,
        Subscription $subscription
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $subscription->salon_id
                === (int) $salon->id,
            404
        );

        $subscription->update([
            'status' => 'cancelled',
        ]);

        return response()->json($subscription);
    }
}
