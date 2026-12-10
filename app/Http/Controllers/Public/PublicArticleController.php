<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Admin\ArticleController;
use App\Http\Controllers\Controller;
use App\Models\Article;
use Illuminate\Http\JsonResponse;

class PublicArticleController extends Controller
{
    /** Publiés et dont la date est atteinte (publication programmée). */
    private function visible()
    {
        return Article::where('status', 'published')->whereNotNull('published_at')->whereDate('published_at', '<=', now()->toDateString());
    }

    public function index(): JsonResponse
    {
        $items = $this->visible()->orderByDesc('published_at')->orderByDesc('id')->get()
            ->map(fn ($a) => $this->present($a))->all();

        return response()->json(['data' => $items]);
    }

    public function show(string $slug): JsonResponse
    {
        return response()->json($this->present($this->visible()->where('slug', $slug)->firstOrFail()));
    }

    private function present(Article $a): array
    {
        $out = ArticleController::present($a);
        unset($out['status']);

        return $out;
    }
}
