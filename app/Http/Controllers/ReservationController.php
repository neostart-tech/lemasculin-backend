<?php

namespace App\Http\Controllers;

use App\Http\Requests\Reservation\RescheduleReservationRequest;
use App\Http\Requests\Reservation\StoreReservationRequest;
use App\Http\Requests\Reservation\UpdateStatusRequest;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Reservation;
use App\Models\Service;
use App\Services\CurrentSalon;
use App\Services\ReservationDepositService;
use App\Services\ReservationRescheduleService;
use Illuminate\Http\Request;

class ReservationController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly ReservationDepositService $deposits,
        private readonly ReservationRescheduleService $reschedules
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $query = Reservation::query()
            ->where('salon_id', $salon->id)
            ->with(['client', 'service', 'employee']);

        if ($request->date) {
            $query->whereDate(
                'scheduled_at',
                $request->date
            );
        }

        if ($request->status) {
            $query->where(
                'status',
                $request->status
            );
        }

        return $query
            ->orderBy('scheduled_at')
            ->paginate($request->per_page ?? 15);
    }

    public function store(StoreReservationRequest $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $validated = $request->validated();

        $service = Service::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($validated['service_id']);

        Client::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($validated['client_id']);

        Employee::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($validated['employee_id']);

        $reservation = Reservation::query()->create([
            ...$validated,
            'salon_id' => $salon->id,
            'total_price' => $service->price,
            'deposit_required_amount' => $this->deposits
                ->requiredAmount($salon, $service),
            'deposit_paid_amount' => 0,
        ]);

        return response()->json($reservation, 201);
    }

    public function show(
        Request $request,
        int $reservation
    ) {
        return $this
            ->reservationForRequest($request, $reservation)
            ->load([
                'client',
                'service',
                'employee',
                'payment',
            ]);
    }

    public function updateStatus(
        UpdateStatusRequest $request,
        int $reservation
    ) {
        $reservationModel = $this->reservationForRequest(
            $request,
            $reservation
        );

        $reservationModel->update(
            $request->validated()
        );

        return response()->json($reservationModel);
    }

    public function reschedule(
        RescheduleReservationRequest $request,
        int $reservation
    ) {
        $salon = $this->currentSalon->forRequest($request);

        $reservationModel = Reservation::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($reservation);

        $result = $this->reschedules
            ->rescheduleForAdministration(
                $salon,
                $reservationModel,
                $request->user(),
                $request->validated()
            );

        return response()->json([
            'message' => 'Réservation déplacée avec succès.',
            ...$result,
        ]);
    }

    public function destroy(
        Request $request,
        int $reservation
    ) {
        $reservationModel = $this->reservationForRequest(
            $request,
            $reservation
        );

        $reservationModel->delete();

        return response()->json(null, 204);
    }

    private function reservationForRequest(
        Request $request,
        int $reservationId
    ): Reservation {
        $salon = $this->currentSalon->forRequest($request);

        return Reservation::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($reservationId);
    }
}
