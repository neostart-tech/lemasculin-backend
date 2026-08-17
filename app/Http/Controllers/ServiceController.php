<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;

class ServiceController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    /**
     * Return active services assigned to the current salon.
     */
    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return Service::query()
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->get();
    }

    /**
     * Create a service for the current salon.
     */
    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'duration_minutes' => 'required|integer|min:1',
            'description' => 'nullable|string',
            'category_name' => 'nullable|string|max:255',
            'category_subtitle' => 'nullable|string|max:255',
        ]);

        $data['salon_id'] = $salon->id;

        $service = Service::create($data);

        return response()->json($service, 201);
    }

    /**
     * Display a service assigned to the current salon.
     */
    public function show(Request $request, Service $service)
    {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $service->salon_id === (int) $salon->id,
            404
        );

        return response()->json($service);
    }

    /**
     * Update a service assigned to the current salon.
     */
    public function update(Request $request, Service $service)
    {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $service->salon_id === (int) $salon->id,
            404
        );

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'duration_minutes' => 'required|integer|min:1',
            'description' => 'nullable|string',
            'category_name' => 'nullable|string|max:255',
            'category_subtitle' => 'nullable|string|max:255',
        ]);

        $service->update($data);

        return response()->json($service);
    }

    /**
     * Delete a service assigned to the current salon.
     */
    public function destroy(Request $request, Service $service)
    {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $service->salon_id === (int) $salon->id,
            404
        );

        $service->delete();

        return response()->json(null, 204);
    }
}
