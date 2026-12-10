<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClosedDay;
use App\Models\OpeningHour;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Horaires de la semaine et jours fermés (lecture : équipe ; écriture : gérant). */
class OpeningHoursController extends Controller
{
    /** Les 7 jours, 1 = lundi … 7 = dimanche. */
    public static function week(): array
    {
        $rows = OpeningHour::all()->keyBy('day_of_week');

        return collect(range(1, 7))->map(function ($d) use ($rows) {
            $row = $rows->get($d);
            $open = $row && $row->is_open && ! empty($row->ranges);

            return ['day_of_week' => $d, 'is_open' => $open, 'ranges' => $open ? array_values($row->ranges) : []];
        })->all();
    }

    public function index(): JsonResponse
    {
        return response()->json(['days' => self::week()]);
    }

    public function update(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*.day_of_week' => ['required', 'integer', 'between:1,7', 'distinct'],
            'days.*.is_open' => ['required', 'boolean'],
            'days.*.ranges' => ['nullable', 'array', 'max:3'],
            'days.*.ranges.*.start' => ['required', 'date_format:H:i'],
            'days.*.ranges.*.end' => ['required', 'date_format:H:i'],
        ]);

        $clean = [];
        foreach ($d['days'] as $i => $day) {
            $ranges = collect($day['ranges'] ?? [])->map(fn ($r) => ['start' => $r['start'], 'end' => $r['end']])->sortBy('start')->values()->all();
            if (! Api::bool($day['is_open'])) {
                $clean[(int) $day['day_of_week']] = [false, []];
                continue;
            }
            $err = null;
            if (! $ranges) {
                $err = 'Ajoutez une plage horaire, ou fermez ce jour.';
            }
            foreach ($ranges as $k => $r) {
                if ($r['start'] >= $r['end']) {
                    $err = 'Dans chaque plage, la fermeture doit être après l’ouverture.';
                } elseif ($k > 0 && $r['start'] < $ranges[$k - 1]['end']) {
                    $err = 'Deux plages se chevauchent : ajustez les heures.';
                }
            }
            if ($err) {
                throw ValidationException::withMessages(["days.$i.ranges" => [$err]]);
            }
            $clean[(int) $day['day_of_week']] = [true, $ranges];
        }

        DB::transaction(function () use ($clean) {
            foreach ($clean as $dow => [$open, $ranges]) {
                OpeningHour::updateOrCreate(['day_of_week' => $dow], ['is_open' => $open, 'ranges' => $ranges]);
            }
        });

        return response()->json(['days' => self::week()]);
    }

    public static function presentClosed(ClosedDay $c): array
    {
        return ['id' => $c->id, 'date' => $c->date->format('Y-m-d'), 'reason' => (string) $c->reason];
    }

    public function closedIndex(): JsonResponse
    {
        $list = ClosedDay::where('date', '>=', now()->format('Y-m-d'))->orderBy('date')->get()->map(fn ($c) => self::presentClosed($c));

        return response()->json(['data' => $list]);
    }

    public function closedStore(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'max:120'],
        ], ['reason.required' => 'Indiquez le motif (par exemple « Jour férié » ou « Congés »).', 'date.required' => 'Choisissez la date à fermer.']);

        if (ClosedDay::where('date', $d['date'])->exists()) {
            throw ValidationException::withMessages(['date' => ['Ce jour est déjà fermé.']]);
        }
        $closed = ClosedDay::create(['date' => $d['date'], 'reason' => $d['reason']]);

        return response()->json(self::presentClosed($closed->fresh()), 201);
    }

    public function closedDestroy(int $id): JsonResponse
    {
        ClosedDay::findOrFail($id)->delete();

        return response()->json(null, 204);
    }
}
