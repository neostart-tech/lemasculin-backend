<?php

namespace App\Http\Controllers;

use App\Models\SitePage;
use App\Models\SiteSetting;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    /**
     * Display a listing of static pages.
     */
    public function pages()
    {
        return SitePage::all();
    }

    /**
     * Display the specified static page by slug.
     */
    public function page($slug)
    {
        return SitePage::where('slug', $slug)->firstOrFail();
    }

    /**
     * Update or create a site setting.
     */
    public function updateSetting(Request $request)
    {
        $request->validate([
            'key' => 'required|string',
        ]);

        $value = $request->value ?? '';

        if ($request->hasFile('value')) {
            $path = $request->file('value')->store('settings', 'public');
            // Sauvegarder le chemin relatif pour que le frontend le gère via config.ts
            $value = 'storage/' . $path;
        }

        $setting = SiteSetting::updateOrCreate(
            ['key' => $request->key],
            ['value' => $value, 'type' => $request->type ?? 'string', 'group' => $request->group ?? 'general']
        );

        return response()->json($setting);
    }

    /**
     * Display all settings of a group.
     */
    public function settings($group = 'general')
    {
        return SiteSetting::where('group', $group)->get();
    }
}
