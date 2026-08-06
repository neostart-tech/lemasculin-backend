<?php

namespace App\Http\Controllers;

use App\Models\Salon;
use App\Models\Service;
use App\Services\EmployeeAvailabilityService;
use App\Services\PublicReservationBookingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class PublicReservationController extends Controller
{
    public function store(
        Request $request,
        PublicReservationBookingService $booking
    ) {
        $salon = $this->salon($request);

        $validated = $request->validate([
            'service_id' => 'required|integer|exists:services,id',
            'date' => 'required|date_format:Y-m-d',
            'time' => 'required|date_format:H:i',
            'nom' => 'required|string|max:255',
            'tel' => 'required|string|max:50',
            'expert' => [
                'nullable',
                'string',
                'max:50',
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ): void {
                    if (
                        $value !== null
                        && $value !== ''
                        && $value !== 'dispo'
                        && !ctype_digit((string) $value)
                    ) {
                        $fail('L’expert sélectionné est invalide.');
                    }
                },
            ],
        ]);

        $reservation = $booking->create($salon, $validated);

        return response()->json([
            'message' => 'Réservation confirmée avec succès.',
            'reservation' => $reservation,
        ], 201);
    }

    public function getSlots(
        Request $request,
        EmployeeAvailabilityService $availability
    ) {
        $salon = $this->salon($request);

        $request->validate([
            'date' => 'required|date',
            'service_id' => 'required|exists:services,id',
        ]);

        $service = Service::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($request->service_id);

        $timezone = (string) (
            data_get($salon->settings, 'timezone')
            ?: config('app.timezone', 'UTC')
        );

        $now = CarbonImmutable::now($timezone);
        $date = (string) $request->date;
        $slots = [];

        for ($hour = 9; $hour < 19; $hour++) {
            foreach ([0, 30] as $minute) {
                $time = sprintf('%02d:%02d', $hour, $minute);

                $startsAt = CarbonImmutable::createFromFormat(
                    'Y-m-d H:i',
                    $date.' '.$time,
                    $timezone
                );

                if (!$startsAt) {
                    continue;
                }

                $unavailable = $startsAt->lessThanOrEqualTo($now);

                if (!$unavailable) {
                    $unavailable = $availability->capacity(
                        $salon,
                        $service,
                        $startsAt
                    ) === 0;
                }

                $slots[] = [
                    'time' => $time,
                    'unavailable' => $unavailable,
                ];
            }
        }

        return response()->json($slots);
    }

    private function salon(Request $request): Salon
    {
        return $request->attributes->get('salon');
    }
}
