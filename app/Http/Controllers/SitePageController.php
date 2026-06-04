<?php

namespace App\Http\Controllers;

use App\Models\SitePage;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SitePageController extends Controller
{
    public function index()
    {
        return response()->json(SitePage::latest()->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'is_active' => 'boolean',
        ]);

        $validated['slug'] = Str::slug($validated['title']);

        $page = SitePage::create($validated);
        return response()->json($page, 201);
    }

    public function show(SitePage $sitePage)
    {
        return response()->json($sitePage);
    }

    public function update(Request $request, SitePage $sitePage)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'is_active' => 'boolean',
        ]);

        $validated['slug'] = Str::slug($validated['title']);

        $sitePage->update($validated);
        return response()->json($sitePage);
    }

    public function destroy(SitePage $sitePage)
    {
        $sitePage->delete();
        return response()->json(null, 204);
    }
}
