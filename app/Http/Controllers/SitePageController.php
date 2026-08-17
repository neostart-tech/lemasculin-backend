<?php

namespace App\Http\Controllers;

use App\Models\SitePage;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SitePageController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return response()->json(
            SitePage::query()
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
            'content' => 'required|string',
            'is_active' => 'boolean',
        ]);

        $validated['slug'] = Str::slug(
            $validated['title']
        );

        $this->assertSlugAvailable(
            (int) $salon->id,
            $validated['slug']
        );

        $page = SitePage::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
        ]);

        return response()->json($page, 201);
    }

    public function show(
        Request $request,
        SitePage $sitePage
    ) {
        $this->assertSalonAccess(
            $request,
            $sitePage
        );

        return response()->json($sitePage);
    }

    public function update(
        Request $request,
        SitePage $sitePage
    ) {
        $salon = $this->assertSalonAccess(
            $request,
            $sitePage
        );

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'is_active' => 'boolean',
        ]);

        $validated['slug'] = Str::slug(
            $validated['title']
        );

        $this->assertSlugAvailable(
            (int) $salon->id,
            $validated['slug'],
            (int) $sitePage->id
        );

        $sitePage->update($validated);

        return response()->json(
            $sitePage->fresh()
        );
    }

    public function destroy(
        Request $request,
        SitePage $sitePage
    ) {
        $this->assertSalonAccess(
            $request,
            $sitePage
        );

        $sitePage->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        Request $request,
        SitePage $sitePage
    ) {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $sitePage->salon_id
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
        $query = SitePage::query()
            ->where('salon_id', $salonId)
            ->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'title' => [
                    'Une page avec ce titre existe déjà.',
                ],
            ]);
        }
    }
}
