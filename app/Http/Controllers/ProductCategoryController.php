<?php

namespace App\Http\Controllers;

use App\Models\ProductCategory;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductCategoryController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return response()->json(
            ProductCategory::query()
                ->where('salon_id', $salon->id)
                ->orderBy('name')
                ->get()
        );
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
                    'product_categories',
                    'name'
                )->where(
                    'salon_id',
                    $salon->id
                ),
            ],
            'description' => [
                'nullable',
                'string',
            ],
        ]);

        $category = ProductCategory::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
        ]);

        return response()->json($category, 201);
    }

    public function show(
        Request $request,
        ProductCategory $productCategory
    ) {
        $this->assertSalonAccess(
            $request,
            $productCategory
        );

        return response()->json($productCategory);
    }

    public function update(
        Request $request,
        ProductCategory $productCategory
    ) {
        $salon = $this->assertSalonAccess(
            $request,
            $productCategory
        );

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique(
                    'product_categories',
                    'name'
                )
                    ->where(
                        'salon_id',
                        $salon->id
                    )
                    ->ignore(
                        $productCategory->id
                    ),
            ],
            'description' => [
                'nullable',
                'string',
            ],
        ]);

        $productCategory->update($validated);

        return response()->json(
            $productCategory->fresh()
        );
    }

    public function destroy(
        Request $request,
        ProductCategory $productCategory
    ) {
        $this->assertSalonAccess(
            $request,
            $productCategory
        );

        $productCategory->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        Request $request,
        ProductCategory $productCategory
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $productCategory->salon_id
                === (int) $salon->id,
            404
        );

        return $salon;
    }
}
