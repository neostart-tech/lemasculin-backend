<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeUnavailability;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class EmployeeAvailabilityManagementService
{
    public function syncServices(
        Employee $employee,
        array $serviceIds
    ): Collection {
        $serviceIds = collect($serviceIds)
            ->map(static fn ($serviceId): int => (int) $serviceId)
            ->unique()
            ->values();

        $validServiceIds = Service::query()
            ->where('salon_id', $employee->salon_id)
            ->whereIn('id', $serviceIds)
            ->pluck('id')
            ->map(static fn ($serviceId): int => (int) $serviceId)
            ->sort()
            ->values();

        if ($validServiceIds->all() !== $serviceIds->sort()->values()->all()) {
            throw ValidationException::withMessages([
                'services' => 'Tous les services doivent appartenir au salon de l’employé.',
            ]);
        }

        return DB::transaction(function () use (
            $employee,
            $validServiceIds
        ): Collection {
            $syncPayload = $validServiceIds->mapWithKeys(
                fn (int $serviceId): array => [
                    $serviceId => ['salon_id' => $employee->salon_id],
                ]
            );

            $employee->services()->sync($syncPayload->all());

            return $employee
                ->services()
                ->orderBy('services.name')
                ->get();
        });
    }

    public function replaceWorkingHours(
        Employee $employee,
        array $workingHours
    ): Collection {
        $normalized = collect($workingHours)
            ->map(
                fn (array $workingHour): array =>
                    $this->normalizeWorkingHour($workingHour)
            )
            ->values();

        $this->assertWorkingHoursDoNotOverlap($normalized);

        return DB::transaction(function () use (
            $employee,
            $normalized
        ): Collection {
            $employee->workingHours()->delete();

            foreach ($normalized as $workingHour) {
                $employee->workingHours()->create($workingHour);
            }

            return $employee
                ->workingHours()
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->get();
        });
    }

    public function createUnavailability(
        Employee $employee,
        User $creator,
        array $data
    ): EmployeeUnavailability {
        if ((int) $creator->salon_id !== (int) $employee->salon_id) {
            throw new LogicException(
                'The creator must belong to the employee salon.'
            );
        }

        $timezone = (string) (
            data_get($employee->salon?->settings, 'timezone')
            ?: config('app.timezone', 'UTC')
        );

        $applicationTimezone = (string) config('app.timezone', 'UTC');

        $startsAt = CarbonImmutable::parse($data['starts_at'], $timezone);
        $endsAt = CarbonImmutable::parse($data['ends_at'], $timezone);

        if (!$startsAt->lessThan($endsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'La fin de l’indisponibilité doit être postérieure au début.',
            ]);
        }

        return DB::transaction(
            fn (): EmployeeUnavailability =>
                $employee->unavailabilities()->create([
                    'starts_at' => $startsAt
                        ->setTimezone($applicationTimezone)
                        ->format('Y-m-d H:i:s'),
                    'ends_at' => $endsAt
                        ->setTimezone($applicationTimezone)
                        ->format('Y-m-d H:i:s'),
                    'type' => $data['type'],
                    'reason' => $data['reason'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $creator->id,
                ])
        );
    }

    public function deleteUnavailability(
        Employee $employee,
        int $unavailabilityId
    ): void {
        DB::transaction(function () use (
            $employee,
            $unavailabilityId
        ): void {
            $unavailability = EmployeeUnavailability::query()
                ->where('salon_id', $employee->salon_id)
                ->where('employee_id', $employee->id)
                ->findOrFail($unavailabilityId);

            $unavailability->delete();
        });
    }

    private function normalizeWorkingHour(array $workingHour): array
    {
        $startMinutes = $this->timeToMinutes($workingHour['start_time']);
        $endMinutes = $this->timeToMinutes($workingHour['end_time']);

        if ($startMinutes >= $endMinutes) {
            throw ValidationException::withMessages([
                'working_hours' => 'Chaque plage doit se terminer après son début.',
            ]);
        }

        return [
            'day_of_week' => (int) $workingHour['day_of_week'],
            'start_time' => $this->normalizeTime($workingHour['start_time']),
            'end_time' => $this->normalizeTime($workingHour['end_time']),
            'is_active' => (bool) ($workingHour['is_active'] ?? true),
        ];
    }

    private function assertWorkingHoursDoNotOverlap(
        SupportCollection $workingHours
    ): void {
        $activeHoursByDay = $workingHours
            ->filter(
                static fn (array $workingHour): bool =>
                    $workingHour['is_active']
            )
            ->groupBy('day_of_week');

        foreach ($activeHoursByDay as $dayHours) {
            $sorted = $dayHours->sortBy('start_time')->values();
            $previousEnd = null;

            foreach ($sorted as $workingHour) {
                $start = $this->timeToMinutes($workingHour['start_time']);

                if ($previousEnd !== null && $start < $previousEnd) {
                    throw ValidationException::withMessages([
                        'working_hours' => 'Les horaires actifs ne doivent pas se chevaucher.',
                    ]);
                }

                $previousEnd = $this->timeToMinutes(
                    $workingHour['end_time']
                );
            }
        }
    }

    private function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    private function timeToMinutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return ($hour * 60) + $minute;
    }
}
