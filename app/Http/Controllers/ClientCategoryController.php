<?php

namespace App\Http\Controllers;

use App\Models\ClientCategory;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClientCategoryController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return ClientCategory::query()
            ->where('salon_id', $salon->id)
            ->withCount([
                'clients' => fn ($query) => $query
                    ->where('salon_id', $salon->id),
            ])
            ->orderBy('name')
            ->get();
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('client_categories', 'name')
                    ->where('salon_id', $salon->id),
            ],
            'description' => [
                'nullable',
                'string',
            ],
            'color' => [
                'sometimes',
                'string',
                'max:7',
            ],
            'discount_percentage' => [
                'sometimes',
                'numeric',
                'min:0',
                'max:100',
            ],
        ]);

        $category = ClientCategory::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
        ]);

        return response()->json($category, 201);
    }

    public function show(
        Request $request,
        ClientCategory $clientCategory
    ) {
        $salon = $this->currentSalon->forRequest($request);

        $this->assertSalonAccess(
            $clientCategory,
            (int) $salon->id
        );

        return $clientCategory->load([
            'clients' => fn ($query) => $query
                ->where('salon_id', $salon->id),
        ]);
    }

    public function update(
        Request $request,
        ClientCategory $clientCategory
    ) {
        $salon = $this->currentSalon->forRequest($request);

        $this->assertSalonAccess(
            $clientCategory,
            (int) $salon->id
        );

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                Rule::unique('client_categories', 'name')
                    ->where('salon_id', $salon->id)
                    ->ignore($clientCategory->id),
            ],
            'description' => [
                'nullable',
                'string',
            ],
            'color' => [
                'sometimes',
                'string',
                'max:7',
            ],
            'discount_percentage' => [
                'sometimes',
                'numeric',
                'min:0',
                'max:100',
            ],
        ]);

        $clientCategory->update($validated);

        return response()->json(
            $clientCategory->fresh()
        );
    }

    public function destroy(
        Request $request,
        ClientCategory $clientCategory
    ) {
        $salon = $this->currentSalon->forRequest($request);

        $this->assertSalonAccess(
            $clientCategory,
            (int) $salon->id
        );

        if (
            $clientCategory->clients()
                ->where('salon_id', $salon->id)
                ->exists()
        ) {
            return response()->json([
                'message' => (
                    'Cette catégorie ne peut pas être supprimée '
                    .'car elle est utilisée.'
                ),
            ], 409);
        }

        $clientCategory->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        ClientCategory $clientCategory,
        int $salonId
    ): void {
        abort_unless(
            (int) $clientCategory->salon_id === $salonId,
            404
        );
    }
}
