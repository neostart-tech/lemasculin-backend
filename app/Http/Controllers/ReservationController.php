<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Models\Service;
use App\Http\Requests\Reservation\StoreReservationRequest;
use App\Http\Requests\Reservation\UpdateStatusRequest;
use Illuminate\Http\Request;

class ReservationController extends Controller
{
    /**
     * Display a listing of bookings.
     */
    public function index(Request $request)
    {
        $query = Reservation::with(['client', 'service', 'employee']);

        if ($request->date) {
            $query->whereDate('scheduled_at', $request->date);
        }

        if ($request->status) {
            $query->where('status', $request->status);
        }

        return $query->orderBy('scheduled_at')->paginate($request->per_page ?? 15);
    }

    /**
     * Create a new booking for a service.
     */
    public function store(StoreReservationRequest $request)
    {
        $service = Service::findOrFail($request->service_id);
        $reservation = Reservation::create(array_merge($request->validated(), [
            'total_price' => $service->price
        ]));
        return response()->json($reservation, 201);
    }

    /**
     * Display the specified booking.
     */
    public function show(Reservation $reservation)
    {
        return $reservation->load(['client', 'service', 'employee', 'payment']);
    }

    /**
     * Update the status of a booking.
     */
    public function updateStatus(UpdateStatusRequest $request, Reservation $reservation)
    {
        $reservation->update($request->validated());
        return response()->json($reservation);
    }

    /**
     * Terminate or cancel a booking.
     */
    public function destroy(Reservation $reservation)
    {
        $reservation->delete();
        return response()->json(null, 204);
    }
}
