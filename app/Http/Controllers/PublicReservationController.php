<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Models\Service;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Salon;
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
    public function getSlots(Request $request)
    {
        $salon = $this->salon($request);

        $request->validate([
            'date' => 'required|date',
            'service_id' => 'required|exists:services,id'
        ]);

        $date = $request->date;
        $service = Service::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($request->service_id);
        $duration = $service->duration_minutes ?? 45; // en minutes

        $salonOpen = 9; // 09:00
        $salonClose = 19; // 19:00

        $reservations = Reservation::with('service')
            ->where('salon_id', $salon->id)
            ->whereDate('scheduled_at', $date)
            ->whereNotIn('status', ['cancelled', 'no-show'])
            ->get();

        $employeesCount = Employee::query()
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->count();
        if ($employeesCount === 0) {
            Employee::create([
                'salon_id' => $salon->id,
                'first_name' => 'Maître',
                'last_name' => 'Barbier',
                'phone' => $this->defaultEmployeePhone($salon),
                'is_active' => true,
            ]);
            $employeesCount = 1;
        }

        $slots = [];
        
        // Générer des créneaux toutes les 30 minutes
        for ($hour = $salonOpen; $hour < $salonClose; $hour++) {
            foreach ([0, 30] as $minute) {
                $timeString = sprintf('%02d:%02d', $hour, $minute);
                $startMinutes = $hour * 60 + $minute;
                $endMinutes = $startMinutes + $duration;

                // Si le service déborde de l'heure de fermeture
                if ($endMinutes > ($salonClose * 60)) {
                    continue;
                }

                // Si le créneau est dans le passé pour aujourd'hui
                $isToday = $date === now()->format('Y-m-d');
                $currentMinutes = now()->hour * 60 + now()->minute;
                if ($isToday && $startMinutes <= $currentMinutes) {
                    $slots[] = [
                        'time' => $timeString,
                        'unavailable' => true
                    ];
                    continue;
                }

                $overlappingReservations = 0;
                foreach ($reservations as $res) {
                    $resStart = \Carbon\Carbon::parse($res->scheduled_at);
                    $resStartMinutes = $resStart->hour * 60 + $resStart->minute;
                    $resDuration = $res->service->duration_minutes ?? 45;
                    $resEndMinutes = $resStartMinutes + $resDuration;

                    // Chevauchement
                    if ($startMinutes < $resEndMinutes && $endMinutes > $resStartMinutes) {
                        $overlappingReservations++;
                    }
                }

                // Si tous les employés sont occupés
                if ($overlappingReservations >= $employeesCount) {
                    $slots[] = [
                        'time' => $timeString,
                        'unavailable' => true
                    ];
                } else {
                    $slots[] = [
                        'time' => $timeString,
                        'unavailable' => false
                    ];
                }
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
