<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Support\Api;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ArticleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Article::query()->orderByDesc('id');
        if ($s = $request->query('status')) {
            $q->where('status', $s);
        }
        if ($term = trim((string) $request->query('q', ''))) {
            $q->where(fn ($w) => $w->where('title', 'like', Api::like($term))->orWhere('slug', 'like', Api::like($term)));
        }

        return response()->json(Api::paginate($q, $request, fn ($a) => self::present($a), [], 20, 100));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(self::present(Article::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $title = $this->clean($data['title']);
        $slug = ($data['slug'] ?? null) ?: $this->uniqueSlug($title);

        $article = new Article([
            'title' => $title, 'slug' => $slug,
            'category' => $this->clean($data['category'] ?? ''), 'excerpt' => $this->clean($data['excerpt'] ?? ''),
            'body' => $this->clean($data['body'] ?? ''), 'image_alt' => $this->clean($data['image_alt'] ?? ''),
            'status' => $data['status'] ?? 'draft',
        ]);
        $article->published_at = $data['published_at'] ?? null;
        if ($article->status === 'published' && ! $article->published_at) {
            $article->published_at = now()->toDateString();
        }
        if ($request->hasFile('image')) {
            $article->image = ImageStore::store($request->file('image'), 'articles')['path'];
        }
        $article->save();

        return response()->json(self::present($article), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $article = Article::findOrFail($id);
        $data = $this->validated($request, $article);

        foreach (['title', 'category', 'excerpt', 'body', 'image_alt'] as $f) {
            if (array_key_exists($f, $data)) {
                $article->{$f} = $this->clean($data[$f] ?? '');
            }
        }
        if (! empty($data['slug'])) {
            $article->slug = $data['slug'];
        }
        if (array_key_exists('status', $data)) {
            $article->status = $data['status'];
        }
        if (array_key_exists('published_at', $data)) {
            $article->published_at = $data['published_at'];
        }
        if ($article->status === 'published' && ! $article->published_at) {
            $article->published_at = now()->toDateString();
        }

        $old = $article->image;
        if ($request->hasFile('image')) {
            $article->image = ImageStore::store($request->file('image'), 'articles')['path'];
        } elseif (Api::bool($request->input('remove_image'))) {
            $article->image = null;
            $article->image_alt = '';
        }
        $article->save();
        if ($old && $old !== $article->image) {
            ImageStore::delete($old);
        }

        return response()->json(self::present($article->fresh()));
    }

    public function destroy(int $id): JsonResponse
    {
        $article = Article::findOrFail($id);
        $article->delete();
        ImageStore::delete($article->image);

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Article $article): array
    {
        $isNew = $article === null;
        $req = $isNew ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$req, 'string', 'min:3', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('articles', 'slug')->ignore($article?->id)],
            'category' => ['nullable', 'string', 'max:40'],
            'excerpt' => ['nullable', 'string', 'max:220'],
            'body' => ['nullable', 'string', 'max:20000'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'image_alt' => ['nullable', 'string', 'max:160'],
            'status' => ['sometimes', Rule::in(['draft', 'published'])],
            'published_at' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'title.required' => 'Donnez un titre à cet article.', 'title.min' => 'Ce titre est trop court.', 'title.max' => 'Ce titre est trop long (120 caractères au maximum).',
            'slug.unique' => 'Cette adresse est déjà utilisée par un autre article.', 'slug.regex' => 'Utilisez seulement des lettres minuscules sans accent, des chiffres et des tirets.',
            'slug.max' => 'Cette adresse est trop longue (80 caractères au maximum).',
            'excerpt.max' => 'Ce résumé est trop long (220 caractères au maximum).', 'body.max' => 'Ce texte est trop long (20000 caractères au maximum).',
            'image.mimes' => 'La photo doit être au format JPG, PNG ou WebP.', 'image.max' => 'La photo ne doit pas dépasser 5 Mo.',
            'status.in' => 'Le statut doit être « draft » ou « published ».', 'published_at.date_format' => 'Cette date n’est pas valide.',
        ]);
    }

    /** Texte simple : on retire toute balise HTML (anti XSS stocké), le texte reste tel quel. */
    private function clean(?string $v): string
    {
        return trim(strip_tags((string) $v));
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::limit(Str::slug($title), 70, '') ?: 'article';
        $slug = $base;
        for ($i = 2; Article::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    public static function present(Article $a): array
    {
        return [
            'id' => $a->id, 'title' => $a->title, 'slug' => $a->slug, 'category' => $a->category ?? '',
            'excerpt' => $a->excerpt ?? '', 'body' => $a->body ?? '', 'image' => Api::fileUrl($a->image),
            'image_alt' => $a->image_alt ?? '', 'status' => $a->status, 'published_at' => Api::day($a->published_at),
        ];
    }
}
