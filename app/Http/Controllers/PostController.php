<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PostController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return response()->json(
            Post::query()
                ->where('salon_id', $salon->id)
                ->latest()
                ->get()
        );
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'excerpt' => 'nullable|string|max:500',
            'content' => 'required|string',
            'is_published' => 'boolean',
        ]);

        $validated['slug'] = Str::slug(
            $validated['title']
        );

        $this->assertSlugAvailable(
            (int) $salon->id,
            $validated['slug']
        );

        if ($validated['is_published'] ?? true) {
            $validated['published_at'] = now();
        }

        if ($request->hasFile('thumbnail')) {
            $path = $request
                ->file('thumbnail')
                ->store('blog', 'public');

            $validated['thumbnail'] = 'storage/'.$path;
        }

        $post = Post::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
        ]);

        return response()->json($post, 201);
    }

    public function show(
        Request $request,
        Post $post
    ) {
        $this->assertSalonAccess(
            $request,
            $post
        );

        return response()->json($post);
    }

    public function update(
        Request $request,
        Post $post
    ) {
        $salon = $this->assertSalonAccess(
            $request,
            $post
        );

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'excerpt' => 'nullable|string|max:500',
            'content' => 'required|string',
            'is_published' => 'boolean',
        ]);

        $validated['slug'] = Str::slug(
            $validated['title']
        );

        $this->assertSlugAvailable(
            (int) $salon->id,
            $validated['slug'],
            (int) $post->id
        );

        if ($request->hasFile('thumbnail')) {
            $path = $request
                ->file('thumbnail')
                ->store('blog', 'public');

            $validated['thumbnail'] = 'storage/'.$path;
        }

        $post->update($validated);

        return response()->json(
            $post->fresh()
        );
    }

    public function destroy(
        Request $request,
        Post $post
    ) {
        $this->assertSalonAccess(
            $request,
            $post
        );

        $post->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        Request $request,
        Post $post
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $post->salon_id
                === (int) $salon->id,
            404
        );

        return $salon;
    }

    private function assertSlugAvailable(
        int $salonId,
        string $slug,
        ?int $ignoreId = null
    ): void {
        $query = Post::query()
            ->where('salon_id', $salonId)
            ->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'title' => [
                    'Un article avec ce titre existe déjà.',
                ],
            ]);
        }
    }
}
