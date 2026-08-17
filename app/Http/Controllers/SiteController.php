<?php

namespace App\Http\Controllers;

use App\Models\SitePage;
use App\Models\SiteSetting;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    /**
     * Display a listing of static pages.
     */
    public function pages(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return SitePage::query()
            ->where('salon_id', $salon->id)
            ->get();
    }

    /**
     * Display the specified static page by slug.
     */
    public function page(
        Request $request,
        string $slug
    ) {
        $salon = $this->currentSalon->forRequest($request);

        return SitePage::query()
            ->where('salon_id', $salon->id)
            ->where('slug', $slug)
            ->firstOrFail();
    }

    /**
     * Update or create a site setting.
     */
    public function updateSetting(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'key' => 'required|string|max:255',
            'type' => 'nullable|string|max:50',
            'group' => 'nullable|string|max:100',
        ]);

        $value = $request->value ?? '';

        if ($request->hasFile('value')) {
            $path = $request
                ->file('value')
                ->store('settings', 'public');

            $value = 'storage/'.$path;
        }

        $setting = SiteSetting::query()->updateOrCreate(
            [
                'salon_id' => $salon->id,
                'key' => $validated['key'],
            ],
            [
                'value' => $value,
                'type' => (
                    $validated['type']
                    ?? 'string'
                ),
                'group' => (
                    $validated['group']
                    ?? 'general'
                ),
            ]
        );

        return response()->json($setting);
    }

    /**
     * Display all settings of a group.
     */
    public function settings(
        Request $request,
        string $group = 'general'
    ) {
        $salon = $this->currentSalon->forRequest($request);

        return SiteSetting::query()
            ->where('salon_id', $salon->id)
            ->where('group', $group)
            ->get();
    }
}
