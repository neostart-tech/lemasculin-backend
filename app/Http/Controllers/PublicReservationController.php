<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Models\Service;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Salon;
use App\Services\EmployeeAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class PublicReservationController extends Controller
{
    /**
     * Gère la création d'une réservation depuis le site public.
     */
    public function store(Request $request)
    {
        $salon = $this->salon($request);

        $request->validate([
            'service_id' => 'required|exists:services,id',
            'date' => 'required|date',
            'time' => 'required|string',
            'nom' => 'required|string|max:255',
            'tel' => 'required|string|max:50',
            'expert' => 'nullable|string',
        ]);

        // Créer une catégorie par défaut si elle n'existe pas
        $defaultCategory = \App\Models\ClientCategory::firstOrCreate(
            ['name' => 'Standard'],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642'
            ]
        );

        $client = Client::firstOrCreate(
            [
                'salon_id' => $salon->id,
                'phone' => $request->tel,
            ],
            [
                'first_name' => $request->nom,
                'last_name' => '',
                'email' => null,
                'client_category_id' => $defaultCategory->id
            ]
        );

        $service = Service::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($request->service_id);

        $employee = null;
        if ($request->expert && $request->expert !== 'dispo') {
            $employee = Employee::query()
                ->where('salon_id', $salon->id)
                ->find($request->expert);
        }
        
        if (!$employee) {
            $employee = Employee::query()
                ->where('salon_id', $salon->id)
                ->where('is_active', true)
                ->first();
            if (!$employee) {
                $employee = Employee::create([
                    'salon_id' => $salon->id,
                    'first_name' => 'Maître',
                    'last_name' => 'Barbier',
                    'phone' => $this->defaultEmployeePhone($salon),
                    'is_active' => true,
                ]);
            }
        }

        if (!$employee) {
            return response()->json(['message' => 'Aucun expert disponible.'], 400);
        }

        $scheduledAt = $request->date . ' ' . $request->time . ':00';

        $reservation = Reservation::create([
            'salon_id' => $salon->id,
            'client_id' => $client->id,
            'service_id' => $service->id,
            'employee_id' => $employee->id,
            'scheduled_at' => $scheduledAt,
            'total_price' => $service->price,
            'status' => 'pending',
            'notes' => 'Réservation web',
        ]);

        return response()->json([
            'message' => 'Réservation confirmée avec succès.',
            'reservation' => $reservation
        ], 201);
    }

    /**
     * Retourne les créneaux disponibles pour une date et un service.
     */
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

        /*
         * Le pas de 30 minutes et la plage 09:00-19:00 sont conservés
         * afin de ne pas modifier le contrat utilisé par le frontend.
         * La disponibilité réelle dépend désormais des compétences,
         * horaires, absences et réservations de chaque employé.
         */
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

    private function defaultEmployeePhone(Salon $salon): string
    {
        return $salon->is_default ? '00000000' : '00000000-'.$salon->id;
    }
}
