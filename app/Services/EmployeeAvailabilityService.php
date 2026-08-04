<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeUnavailability;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

class EmployeeAvailabilityService
{
    private const DEFAULT_DURATION_MINUTES = 45;

    /**
     * Ces statuts ne doivent pas immobiliser un employé.
     * Tous les autres statuts conservent le comportement historique.
     */
    private const NON_BLOCKING_RESERVATION_STATUSES = [
        'cancelled',
        'no-show',
    ];

    /**
     * Retourne les employés réellement disponibles pour le créneau demandé.
     */
    public function availableEmployees(
        Salon $salon,
        Service $service,
        CarbonInterface|string $startsAt
    ): Collection {
        $this->assertServiceBelongsToSalon($salon, $service);

        [$localStart, $localEnd, $databaseStart, $databaseEnd]
            = $this->slotPeriod($salon, $service, $startsAt);

        /*
         * Les horaires hebdomadaires actuels ne permettent pas
         * de représenter une plage traversant minuit.
         */
        if (!$localStart->isSameDay($localEnd)) {
            return new Collection();
        }

        $employees = Employee::query()
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->whereHas('services', function ($query) use (
                $salon,
                $service
            ): void {
                $query
                    ->whereKey($service->id)
                    ->where('services.salon_id', $salon->id);
            })
            ->whereHas('workingHours', function ($query) use (
                $salon,
                $localStart,
                $localEnd
            ): void {
                $query
                    ->where('salon_id', $salon->id)
                    ->where('day_of_week', $localStart->dayOfWeekIso)
                    ->where('is_active', true)
                    ->where(
                        'start_time',
                        '<=',
                        $localStart->format('H:i:s')
                    )
                    ->where(
                        'end_time',
                        '>=',
                        $localEnd->format('H:i:s')
                    );
            })
            ->orderBy('id')
            ->get();

        if ($employees->isEmpty()) {
            return $employees;
        }

        $employeeIds = $employees->modelKeys();

        $unavailableEmployeeIds = EmployeeUnavailability::query()
            ->where('salon_id', $salon->id)
            ->whereIn('employee_id', $employeeIds)
            ->where('starts_at', '<', $databaseEnd)
            ->where('ends_at', '>', $databaseStart)
            ->pluck('employee_id');

        $reservedEmployeeIds = Reservation::query()
            ->join(
                'services as reservation_services',
                'reservation_services.id',
                '=',
                'reservations.service_id'
            )
            ->where('reservations.salon_id', $salon->id)
            ->where('reservation_services.salon_id', $salon->id)
            ->whereIn('reservations.employee_id', $employeeIds)
            ->whereNotIn(
                'reservations.status',
                self::NON_BLOCKING_RESERVATION_STATUSES
            )
            ->where('reservations.scheduled_at', '<', $databaseEnd)
            ->whereRaw(
                'DATE_ADD(
                    reservations.scheduled_at,
                    INTERVAL COALESCE(
                        reservation_services.duration_minutes,
                        45
                    ) MINUTE
                ) > ?',
                [$databaseStart]
            )
            ->pluck('reservations.employee_id');

        $blockedEmployeeIds = $unavailableEmployeeIds
            ->merge($reservedEmployeeIds)
            ->map(static fn ($employeeId): int => (int) $employeeId)
            ->unique();

        return $employees
            ->reject(
                static fn (Employee $employee): bool =>
                    $blockedEmployeeIds->contains((int) $employee->id)
            )
            ->values();
    }

    /**
     * Retourne le nombre de réservations simultanées encore possibles.
     */
    public function capacity(
        Salon $salon,
        Service $service,
        CarbonInterface|string $startsAt
    ): int {
        return $this
            ->availableEmployees($salon, $service, $startsAt)
            ->count();
    }

    /**
     * Vérifie la disponibilité d'un employé précis.
     */
    public function isEmployeeAvailable(
        Employee $employee,
        Service $service,
        CarbonInterface|string $startsAt
    ): bool {
        if ((int) $employee->salon_id !== (int) $service->salon_id) {
            return false;
        }

        $salon = $employee->salon()->firstOrFail();

        return $this
            ->availableEmployees($salon, $service, $startsAt)
            ->contains(
                static fn (Employee $availableEmployee): bool =>
                    (int) $availableEmployee->id === (int) $employee->id
            );
    }

    private function assertServiceBelongsToSalon(
        Salon $salon,
        Service $service
    ): void {
        if ((int) $service->salon_id !== (int) $salon->id) {
            throw new LogicException(
                'The requested service does not belong to the salon.'
            );
        }
    }

    /**
     * @return array{
     *     0: CarbonImmutable,
     *     1: CarbonImmutable,
     *     2: string,
     *     3: string
     * }
     */
    private function slotPeriod(
        Salon $salon,
        Service $service,
        CarbonInterface|string $startsAt
    ): array {
        $salonTimezone = (string) (
            data_get($salon->settings, 'timezone')
            ?: config('app.timezone', 'UTC')
        );

        $localStart = $startsAt instanceof CarbonInterface
            ? CarbonImmutable::instance($startsAt)
                ->setTimezone($salonTimezone)
            : CarbonImmutable::parse($startsAt, $salonTimezone);

        $duration = max(
            1,
            (int) (
                $service->duration_minutes
                ?: self::DEFAULT_DURATION_MINUTES
            )
        );

        $localEnd = $localStart->addMinutes($duration);

        $applicationTimezone = (string) config(
            'app.timezone',
            'UTC'
        );

        return [
            $localStart,
            $localEnd,
            $localStart
                ->setTimezone($applicationTimezone)
                ->format('Y-m-d H:i:s'),
            $localEnd
                ->setTimezone($applicationTimezone)
                ->format('Y-m-d H:i:s'),
        ];
    }
}
