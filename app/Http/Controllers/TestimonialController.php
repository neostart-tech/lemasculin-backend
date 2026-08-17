<?php

namespace App\Http\Controllers;

use App\Models\Testimonial;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;

class TestimonialController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return response()->json(
            Testimonial::query()
                ->where('salon_id', $salon->id)
                ->latest()
                ->get()
        );
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'client_name' => 'required|string|max:255',
            'client_job' => 'nullable|string|max:255',
            'content' => 'required|string',
            'rating' => 'required|integer|min:1|max:5',
            'is_active' => 'boolean',
        ]);

        $testimonial = Testimonial::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
        ]);

        return response()->json(
            $testimonial,
            201
        );
    }

    public function show(
        Request $request,
        Testimonial $testimonial
    ) {
        $this->assertSalonAccess(
            $request,
            $testimonial
        );

        return response()->json($testimonial);
    }

    public function update(
        Request $request,
        Testimonial $testimonial
    ) {
        $this->assertSalonAccess(
            $request,
            $testimonial
        );

        $validated = $request->validate([
            'client_name' => 'required|string|max:255',
            'client_job' => 'nullable|string|max:255',
            'content' => 'required|string',
            'rating' => 'required|integer|min:1|max:5',
            'is_active' => 'boolean',
        ]);

        $testimonial->update($validated);

        return response()->json(
            $testimonial->fresh()
        );
    }

    public function destroy(
        Request $request,
        Testimonial $testimonial
    ) {
        $this->assertSalonAccess(
            $request,
            $testimonial
        );

        $testimonial->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        Request $request,
        Testimonial $testimonial
    ): void {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $testimonial->salon_id
                === (int) $salon->id,
            404
        );
    }
}
