<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Review::query()->orderByDesc('created_at')->orderByDesc('id');
        if (in_array($request->query('status'), ['draft', 'published'], true)) {
            $q->where('status', $request->query('status'));
        }

        return response()->json(Api::paginate($q, $request, fn ($r) => self::present($r), [], 20, 100));
    }

    /** Modération : publier ou masquer un avis. */
    public function update(Request $request, int $id): JsonResponse
    {
        $review = Review::findOrFail($id);
        $data = $request->validate(['status' => ['required', Rule::in(['draft', 'published'])]], ['status.in' => 'Le statut doit être « draft » ou « published ».']);
        $review->update(['status' => $data['status']]);

        return response()->json(self::present($review));
    }

    public function destroy(int $id): JsonResponse
    {
        Review::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    public static function present(Review $r): array
    {
        return ['id' => $r->id, 'author' => $r->author, 'quote' => $r->quote, 'service' => $r->service ?? '', 'status' => $r->status, 'created_at' => Api::iso($r->created_at)];
    }
}
