<?php

namespace App\Http\Controllers;

use App\Models\ClientCategory;
use Illuminate\Http\Request;

class ClientCategoryController extends Controller
{
    /**
     * Display a listing of client categories.
     */
    public function index()
    {
        return ClientCategory::withCount('clients')->get();
    }

    /**
     * Create a new category for the shop.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:50',
            'color' => 'sometimes|string|max:7',
            'discount_percentage' => 'sometimes|numeric|min:0|max:100'
        ]);

        $category = ClientCategory::create($request->all());
        return response()->json($category, 201);
    }

    /**
     * Display the specified category.
     */
    public function show(ClientCategory $clientCategory)
    {
        return $clientCategory->load('clients');
    }

    /**
     * Update the specified category.
     */
    public function update(Request $request, ClientCategory $clientCategory)
    {
        $clientCategory->update($request->all());
        return response()->json($clientCategory);
    }

    /**
     * Delete a category.
     */
    public function destroy(ClientCategory $clientCategory)
    {
        $clientCategory->delete();
        return response()->json(null, 204);
    }
}
