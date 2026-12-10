<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Admin\OpeningHoursController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Controller;
use App\Models\ClosedDay;
use App\Models\Reservation;
use App\Models\Service;
use App\Services\SlotService;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Routes publiques du catalogue et de la réservation (aucune donnée personnelle). */
class BookingController extends Controller
{
    public function services(): JsonResponse
    {
        $list = Service::where('is_active', true)->orderBy('position')->orderBy('name')->get()->map(fn ($s) => ServiceController::present($s))->values();

        return response()->json(['data' => $list]);
    }

    public function openingHours(): JsonResponse
    {
        $closed = ClosedDay::where('date', '>=', now()->format('Y-m-d'))->orderBy('date')->get()
            ->map(fn ($c) => ['date' => $c->date->format('Y-m-d'), 'reason' => (string) $c->reason])->values();

        return response()->json(['days' => OpeningHoursController::week(), 'closed_days' => $closed]);
    }

    public function site(): JsonResponse
    {
        return response()->json(SettingsController::site());
    }

    public function zones(): JsonResponse
    {
        return response()->json(['data' => SettingsController::zones()]);
    }

    /** Soins demandés (service_id + service_ids), actifs ; erreur 422 sinon. @return \Illuminate\Support\Collection<int,Service> */
    private function chosen(array $ids): \Illuminate\Support\Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $services = Service::where('is_active', true)->whereIn('id', $ids)->get()->sortBy(fn ($s) => array_search($s->id, $ids))->values();
        if (! $ids || $services->count() !== count($ids)) {
            throw ValidationException::withMessages(['service_id' => ['Ce soin n’est plus proposé. Choisissez-en un autre.']]);
        }

        return $services;
    }

    private function duration($services): int
    {
        return max(5, (int) $services->sum('duration_minutes'));
    }

    public function slots(Request $request, SlotService $slots): JsonResponse
    {
        $d = Fr::validate($request, [
            'date' => ['required', 'date_format:Y-m-d'],
            'service_id' => ['required', 'integer'],
            'service_ids' => ['nullable', 'string', 'max:100', 'regex:/^\d+(,\d+){0,9}$/'],
        ]);
        $ids = isset($d['service_ids']) ? explode(',', $d['service_ids']) : [$d['service_id']];
        $duration = $this->duration($this->chosen($ids));

        return response()->json($slots->slots($d['date'], $duration));
    }

    public function reserve(Request $request, SlotService $slots): JsonResponse
    {
        $request->merge(['tel' => Api::phone((string) $request->input('tel'))]);
        $d = Fr::validate($request, [
            'service_id' => ['required', 'integer'],
            'service_ids' => ['nullable', 'array', 'max:10'],
            'service_ids.*' => ['integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'nom' => ['required', 'string', 'max:100'],
            'tel' => ['required', 'string', 'min:8', 'max:20'],
            'expert' => ['nullable', 'string', 'max:100'],
            'promo_code' => ['nullable', 'string', 'max:50'],
        ], ['nom.required' => 'Indiquez votre nom.', 'tel.required' => 'Indiquez un numéro de téléphone.', 'tel.min' => 'Ce numéro n’est pas valide.']);

        $ids = ! empty($d['service_ids']) ? $d['service_ids'] : [$d['service_id']];
        $services = $this->chosen($ids);
        $duration = $this->duration($services);
        $start = Carbon::createFromFormat('Y-m-d H:i', "{$d['date']} {$d['time']}");
        $user = auth('sanctum')->user();

        $reservation = DB::transaction(function () use ($slots, $start, $duration, $services, $d, $user) {
            if ($why = $slots->refusal($start, $duration)) {
                throw ValidationException::withMessages(['time' => [$why]]);
            }
            $prices = $services->pluck('price');
            // Un soin « sur demande » rend le total inconnu.
            $total = $prices->contains(null) ? null : (int) $prices->sum();

            return Reservation::create([
                'service_id' => $services->first()->id, 'service_ids' => $services->pluck('id')->all(),
                'service_name' => $services->pluck('name')->implode(' + '), 'nom' => $d['nom'], 'tel' => $d['tel'],
                'scheduled_at' => $start->format('Y-m-d H:i:s'), 'duration_minutes' => $duration, 'total_price' => $total,
                'status' => 'pending', 'promo_code' => $d['promo_code'] ?? null,
                'note' => ! empty($d['expert']) ? 'Coiffeur souhaité : '.$d['expert'] : null,
                'user_id' => $user && $user->active && $user->role === 'client' ? $user->id : null,
            ]);
        });

        return response()->json([
            'message' => 'Votre demande de rendez-vous est enregistrée. Nous vous confirmons très vite.',
            'reservation' => [
                'id' => $reservation->id, 'service_id' => $reservation->service_id,
                'scheduled_at' => $start->format('Y-m-d H:i:s'), 'total_price' => Api::money($reservation->total_price) ?? '0',
                'status' => $reservation->status,
            ],
        ], 201);
    }
}
