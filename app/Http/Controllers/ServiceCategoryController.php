<?php

namespace App\Http\Controllers;

use App\Models\ServiceCategory;
use Illuminate\Http\Request;

class ServiceCategoryController extends Controller
{
    public function index(Request $request)
    {
        return ServiceCategory::orderBy('order_index')->get();
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:service_categories,name',
            'subtitle' => 'nullable|string|max:255',
            'order_index' => 'nullable|integer',
            'is_active' => 'boolean'
        ]);

        $category = ServiceCategory::create($request->all());
        return response()->json($category, 201);
    }

    public function show(ServiceCategory $serviceCategory)
    {
        return $serviceCategory;
    }

    public function update(Request $request, ServiceCategory $serviceCategory)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:service_categories,name,' . $serviceCategory->id,
            'subtitle' => 'nullable|string|max:255',
            'order_index' => 'nullable|integer',
            'is_active' => 'boolean'
        ]);

        $serviceCategory->update($request->all());
        return response()->json($serviceCategory);
    }

    public function destroy(ServiceCategory $serviceCategory)
    {
        $serviceCategory->delete();
        return response()->json(null, 204);
    }
}
