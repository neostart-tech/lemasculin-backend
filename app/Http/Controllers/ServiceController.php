<?php

namespace App\Http\Controllers;

use App\Models\Service;
use Illuminate\Http\Request;

class ServiceController extends Controller
{
    /**
     * Display a listing of services.
     */
    public function index(Request $request)
    {
        return Service::where('is_active', true)->get();
    }

    /**
     * Create a new service for the shop catalog.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'duration_minutes' => 'required|integer|min:1',
            'description' => 'nullable|string',
            'category_name' => 'nullable|string|max:255',
            'category_subtitle' => 'nullable|string|max:255'
        ]);

        $service = Service::create($request->all());
        return response()->json($service, 201);
    }

    /**
     * Update an existing service.
     */
    public function update(Request $request, Service $service)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'duration_minutes' => 'required|integer|min:1',
            'description' => 'nullable|string',
            'category_name' => 'nullable|string|max:255',
            'category_subtitle' => 'nullable|string|max:255'
        ]);
        
        $service->update($request->all());
        return response()->json($service);
    }

    /**
     * Delete a service.
     */
    public function destroy(Service $service)
    {
        $service->delete();
        return response()->json(null, 204);
    }
}
