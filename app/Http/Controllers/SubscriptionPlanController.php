<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionPlan;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;

class SubscriptionPlanController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return SubscriptionPlan::query()
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->get();
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
            ],
            'description' => [
                'nullable',
                'string',
            ],
            'price' => [
                'required',
                'numeric',
                'min:0',
            ],
            'duration_days' => [
                'required',
                'integer',
                'min:1',
            ],
            'max_uses' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $plan = SubscriptionPlan::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
        ]);

        return response()->json($plan, 201);
    }

    public function show(
        Request $request,
        SubscriptionPlan $subscriptionPlan
    ) {
        $this->assertSalonAccess(
            $request,
            $subscriptionPlan
        );

        return response()->json($subscriptionPlan);
    }

    public function update(
        Request $request,
        SubscriptionPlan $subscriptionPlan
    ) {
        $this->assertSalonAccess(
            $request,
            $subscriptionPlan
        );

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
            ],
            'description' => [
                'sometimes',
                'nullable',
                'string',
            ],
            'price' => [
                'sometimes',
                'numeric',
                'min:0',
            ],
            'duration_days' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'max_uses' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
            ],
            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $subscriptionPlan->update($validated);

        return response()->json(
            $subscriptionPlan->fresh()
        );
    }

    public function destroy(
        Request $request,
        SubscriptionPlan $subscriptionPlan
    ) {
        $this->assertSalonAccess(
            $request,
            $subscriptionPlan
        );

        if ($subscriptionPlan->subscriptions()->exists()) {
            return response()->json([
                'message' => (
                    'Ce forfait ne peut pas être supprimé '
                    .'car il est déjà utilisé.'
                ),
            ], 409);
        }

        $subscriptionPlan->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        Request $request,
        SubscriptionPlan $subscriptionPlan
    ): void {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $subscriptionPlan->salon_id
                === (int) $salon->id,
            404
        );
    }
}
