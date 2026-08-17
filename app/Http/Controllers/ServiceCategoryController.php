<?php

namespace App\Http\Controllers;

use App\Models\ServiceCategory;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServiceCategoryController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return ServiceCategory::query()
            ->where('salon_id', $salon->id)
            ->orderBy('order_index')
            ->get();
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique(
                    'service_categories',
                    'name'
                )->where(
                    'salon_id',
                    $salon->id
                ),
            ],
            'subtitle' => [
                'nullable',
                'string',
                'max:255',
            ],
            'order_index' => [
                'nullable',
                'integer',
            ],
            'is_active' => [
                'boolean',
            ],
        ]);

        $category = ServiceCategory::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
        ]);

        return response()->json($category, 201);
    }

    public function show(
        Request $request,
        ServiceCategory $serviceCategory
    ) {
        $this->assertSalonAccess(
            $request,
            $serviceCategory
        );

        return $serviceCategory;
    }

    public function update(
        Request $request,
        ServiceCategory $serviceCategory
    ) {
        $salon = $this->assertSalonAccess(
            $request,
            $serviceCategory
        );

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique(
                    'service_categories',
                    'name'
                )
                    ->where(
                        'salon_id',
                        $salon->id
                    )
                    ->ignore(
                        $serviceCategory->id
                    ),
            ],
            'subtitle' => [
                'nullable',
                'string',
                'max:255',
            ],
            'order_index' => [
                'nullable',
                'integer',
            ],
            'is_active' => [
                'boolean',
            ],
        ]);

        $serviceCategory->update($validated);

        return response()->json(
            $serviceCategory->fresh()
        );
    }

    public function destroy(
        Request $request,
        ServiceCategory $serviceCategory
    ) {
        $this->assertSalonAccess(
            $request,
            $serviceCategory
        );

        $serviceCategory->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        Request $request,
        ServiceCategory $serviceCategory
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $serviceCategory->salon_id
                === (int) $salon->id,
            404
        );

        return $salon;
    }
}
