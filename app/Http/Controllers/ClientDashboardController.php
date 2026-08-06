<?php

namespace App\Http\Controllers;

use App\Http\Requests\Reservation\RescheduleReservationRequest;
use App\Models\Client;
use App\Models\Reservation;
use App\Services\CurrentSalon;
use App\Services\ReservationRescheduleService;
use Illuminate\Http\Request;

class ClientDashboardController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly ReservationRescheduleService $reschedules
    ) {
    }

    public function reservations(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $client = $this->clientForRequest($request, $salon->id);

        if (!$client) {
            return response()->json([]);
        }

        return response()->json(
            $client
                ->reservations()
                ->where('salon_id', $salon->id)
                ->with(['service', 'employee'])
                ->orderByDesc('created_at')
                ->get()
        );
    }

    public function reschedule(
        RescheduleReservationRequest $request,
        int $reservation
    ) {
        $salon = $this->currentSalon->forRequest($request);
        $client = $this->clientForRequest(
            $request,
            $salon->id
        );

        abort_unless($client instanceof Client, 404);

        $reservationModel = Reservation::query()
            ->where('salon_id', $salon->id)
            ->where('client_id', $client->id)
            ->findOrFail($reservation);

        $result = $this->reschedules->rescheduleForClient(
            $salon,
            $reservationModel,
            $client,
            $request->user(),
            $request->validated()
        );

        return response()->json([
            'message' => 'Réservation déplacée avec succès.',
            ...$result,
        ]);
    }

    private function clientForRequest(
        Request $request,
        int $salonId
    ): ?Client {
        return Client::query()
            ->where('salon_id', $salonId)
            ->where('user_id', $request->user()->id)
            ->first();
    }
}
