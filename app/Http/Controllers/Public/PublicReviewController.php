<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicReviewController extends Controller
{
    public function index(): JsonResponse
    {
        $items = Review::where('status', 'published')->orderByDesc('id')->get()
            ->map(fn ($r) => ['id' => $r->id, 'author' => $r->author, 'quote' => $r->quote, 'service' => $r->service ?? ''])->all();

        return response()->json(['data' => $items]);
    }

    /** DÃ©pÃ´t d'un avis : il reste en brouillon jusqu'Ã  validation par l'Ã©quipe. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'author' => ['required', 'string', 'min:2', 'max:60'],
            'quote' => ['required', 'string', 'min:10', 'max:400'],
            'service' => ['nullable', 'string', 'max:60'],
        ], [
            'author.required' => 'Indiquez votre prÃ©nom.', 'author.min' => 'Ce prÃ©nom est trop court.', 'author.max' => 'Ce prÃ©nom est trop long (60 caractÃ¨res au maximum).',
            'quote.required' => 'Ã‰crivez votre avis.', 'quote.min' => 'Votre avis est trop court.', 'quote.max' => 'Votre avis est trop long (400 caractÃ¨res au maximum).',
            'service.max' => 'Ce nom est trop long (60 caractÃ¨res au maximum).',
        ]);
        $author = trim(strip_tags($data['author']));
        $quote = trim(strip_tags($data['quote']));
        if (mb_strlen($author) < 2 || mb_strlen($quote) < 10) {
            return response()->json(['message' => 'VÃ©rifiez les champs signalÃ©s.', 'errors' => ['quote' => ['Votre avis est invalide.']]], 422);
        }

        Review::create([
            'author' => $author, 'quote' => $quote, 'service' => trim(strip_tags((string) ($data['service'] ?? ''))),
            'status' => config('reviews.auto_publish') ? 'published' : 'draft', 'user_id' => auth('sanctum')->user()?->id,
        ]);

        return response()->json(['message' => 'Merci pour votre avis !'], 201);
    }
}

