<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;

/** GET /stock : public = produits visibles ; équipe connectée (jeton facultatif) = tous les produits. */
class StockController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $user = auth('sanctum')->user();
        $q = Product::query()->orderBy('name')->orderBy('id');
        if (! ($user && $user->active && $user->isStaff())) {
            $q->where('is_active', true);
        }

        return response()->json($q->get()->map(fn ($p) => ProductController::present($p))->values());
    }
}
