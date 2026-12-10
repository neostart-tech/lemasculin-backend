<?php

namespace App\Services;

use App\Models\ClosedDay;
use App\Models\OpeningHour;
use App\Models\Reservation;
use Illuminate\Support\Carbon;

/** Règles de disponibilité : horaires, jours fermés, durée des soins, rendez-vous déjà pris. Heure de Lomé partout. */
class SlotService
{
    /** Rendez-vous qui libèrent le créneau. */
    public const FREEING = ['cancelled', 'no_show'];

    /** Plages d'ouverture d'un jour (liste vide = fermé). @return array<int,array{start:string,end:string}> */
    public function rangesFor(string $date): array
    {
        if (ClosedDay::where('date', $date)->exists()) {
            return [];
        }
        $day = OpeningHour::find(Carbon::parse($date)->dayOfWeekIso);

        return $day && $day->is_open ? array_values($day->ranges ?? []) : [];
    }

    public static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($time, 0, 5)));

        return $h * 60 + $m;
    }

    public static function time(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Créneaux d'un jour : [{time, unavailable}], sans aucun créneau passé. */
    public function slots(string $date, int $duration): array
    {
        $now = now();
        $step = max(5, (int) config('booking.step_minutes'));
        $slots = [];
        foreach ($this->rangesFor($date) as $range) {
            for ($t = self::minutes($range['start']); $t + $duration <= self::minutes($range['end']); $t += $step) {
                $start = Carbon::parse($date)->setTime(intdiv($t, 60), $t % 60);
                if ($start->lte($now)) {
                    continue;
                }
                $slots[] = ['time' => self::time($t), 'unavailable' => ! $this->isFree($start, $duration)];
            }
        }

        return $slots;
    }

    /** Le créneau [début, début + durée] est-il libre (capacité non atteinte) ? */
    public function isFree(Carbon $start, int $duration, ?int $ignoreId = null): bool
    {
        $end = $start->copy()->addMinutes($duration);
        $day = $start->format('Y-m-d');
        $overlaps = Reservation::query()
            ->where('scheduled_at', '>=', "$day 00:00:00")->where('scheduled_at', '<=', "$day 23:59:59")
            ->whereNotIn('status', self::FREEING)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['scheduled_at', 'duration_minutes'])
            ->filter(function ($r) use ($start, $end) {
                $s = Carbon::parse($r->scheduled_at);
                $e = $s->copy()->addMinutes($r->duration_minutes ?: (int) config('booking.default_duration'));

                return $s->lt($end) && $e->gt($start);
            })->count();

        return $overlaps < max(1, (int) config('booking.capacity'));
    }

    /** Message d'erreur si le client ne peut pas réserver ce créneau, null sinon. */
    public function refusal(Carbon $start, int $duration): ?string
    {
        if ($start->lte(now())) {
            return 'Ce créneau est déjà passé.';
        }
        if ($start->gt(now()->addDays((int) config('booking.max_days_ahead')))) {
            return 'Ce jour est trop éloigné pour réserver en ligne.';
        }
        $date = $start->format('Y-m-d');
        if (ClosedDay::where('date', $date)->exists()) {
            return 'Le salon est fermé ce jour-là.';
        }
        $from = self::minutes($start->format('H:i'));
        $fits = collect($this->rangesFor($date))->contains(fn ($r) => $from >= self::minutes($r['start']) && $from + $duration <= self::minutes($r['end']));
        if (! $fits) {
            return 'Ce créneau est en dehors des horaires d’ouverture.';
        }
        if (! $this->isFree($start, $duration)) {
            return 'Ce créneau vient d’être pris. Choisissez une autre heure.';
        }

        return null;
    }
}
