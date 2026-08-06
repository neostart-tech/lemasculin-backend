<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Reservation;
use App\Models\ReservationReschedule;
use App\Models\Salon;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReservationRescheduleService
{
    private const RESCHEDULABLE_STATUSES = [
        'pending',
        'confirmed',
    ];

    private const FREE_NOTICE_HOURS = 24;

    public function __construct(
        private readonly EmployeeAvailabilityService $availability
    ) {
    }

    public function rescheduleForClient(
        Salon $salon,
        Reservation $reservation,
        Client $client,
        User $actor,
        array $data
    ): array {
        return $this->reschedule(
            $salon,
            $reservation,
            $actor,
            $data,
            'client',
            $client
        );
    }

    public function rescheduleForAdministration(
        Salon $salon,
        Reservation $reservation,
        User $actor,
        array $data
    ): array {
        return $this->reschedule(
            $salon,
            $reservation,
            $actor,
            $data,
            'admin'
        );
    }

    private function reschedule(
        Salon $salon,
        Reservation $reservation,
        User $actor,
        array $data,
        string $source,
        ?Client $client = null
    ): array {
        return DB::transaction(function () use (
            $salon,
            $reservation,
            $actor,
            $data,
            $source,
            $client
        ): array {
            $lockedReservation = Reservation::query()
                ->where('salon_id', $salon->id)
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $client !== null
                && (
                    (int) $client->salon_id !== (int) $salon->id
                    || (int) $lockedReservation->client_id
                        !== (int) $client->id
                )
            ) {
                abort(404);
            }

            if (
                !in_array(
                    $lockedReservation->status,
                    self::RESCHEDULABLE_STATUSES,
                    true
                )
            ) {
                throw ValidationException::withMessages([
                    'reservation' => (
                        'Cette réservation ne peut plus être déplacée.'
                    ),
                ]);
            }

            $service = Service::query()
                ->where('salon_id', $salon->id)
                ->findOrFail($lockedReservation->service_id);

            $timezone = $this->timezone($salon);
            $now = CarbonImmutable::now($timezone);

            $oldStartsAt = CarbonImmutable::instance(
                $lockedReservation->scheduled_at
            )->setTimezone($timezone);

            if ($oldStartsAt->lessThanOrEqualTo($now)) {
                throw ValidationException::withMessages([
                    'reservation' => (
                        'Cette réservation est déjà passée.'
                    ),
                ]);
            }

            $wasFree = false;

            if ($source === 'client') {
                $this->assertClientFreeRescheduleAllowed(
                    $lockedReservation,
                    $oldStartsAt,
                    $now
                );

                $wasFree = true;
            }

            $newStartsAt = CarbonImmutable::createFromFormat(
                'Y-m-d H:i',
                $data['date'].' '.$data['time'],
                $timezone
            );

            if (
                !$newStartsAt
                || $newStartsAt->lessThanOrEqualTo($now)
            ) {
                throw ValidationException::withMessages([
                    'time' => 'Le nouveau créneau doit être à venir.',
                ]);
            }

            $applicationTimezone = (string) config(
                'app.timezone',
                'UTC'
            );

            $databaseNewStartsAt = $newStartsAt
                ->setTimezone($applicationTimezone)
                ->format('Y-m-d H:i:s');

            $databaseOldStartsAt = $oldStartsAt
                ->setTimezone($applicationTimezone)
                ->format('Y-m-d H:i:s');

            if ($databaseNewStartsAt === $databaseOldStartsAt) {
                throw ValidationException::withMessages([
                    'time' => (
                        'Le nouveau créneau doit être différent.'
                    ),
                ]);
            }

            $requestedEmployeeId = $this->requestedEmployeeId(
                $data['expert'] ?? null
            );

            $employee = $this->availability
                ->lockAvailableEmployee(
                    $salon,
                    $service,
                    $newStartsAt,
                    $requestedEmployeeId,
                    $lockedReservation->id
                );

            if (!$employee) {
                throw ValidationException::withMessages([
                    'time' => (
                        'Aucun expert disponible pour ce créneau.'
                    ),
                ]);
            }

            $oldEmployeeId = $lockedReservation->employee_id;

            $lockedReservation->update([
                'employee_id' => $employee->id,
                'scheduled_at' => $databaseNewStartsAt,
                'reschedule_count' => (
                    (int) $lockedReservation->reschedule_count + 1
                ),
                'last_rescheduled_at' => CarbonImmutable::now(
                    $applicationTimezone
                )->format('Y-m-d H:i:s'),
            ]);

            $history = ReservationReschedule::query()->create([
                'salon_id' => $salon->id,
                'reservation_id' => $lockedReservation->id,
                'old_employee_id' => $oldEmployeeId,
                'new_employee_id' => $employee->id,
                'rescheduled_by_user_id' => $actor->id,
                'old_scheduled_at' => $databaseOldStartsAt,
                'new_scheduled_at' => $databaseNewStartsAt,
                'source' => $source,
                'was_free' => $wasFree,
                'reason' => $data['reason'] ?? null,
            ]);

            return [
                'reservation' => $lockedReservation
                    ->fresh()
                    ->load(['service', 'employee']),
                'reschedule' => [
                    'id' => $history->id,
                    'old_scheduled_at' => $history->old_scheduled_at,
                    'new_scheduled_at' => $history->new_scheduled_at,
                    'source' => $history->source,
                    'was_free' => $history->was_free,
                    'reason' => $history->reason,
                    'created_at' => $history->created_at,
                ],
            ];
        }, 3);
    }

    private function assertClientFreeRescheduleAllowed(
        Reservation $reservation,
        CarbonImmutable $oldStartsAt,
        CarbonImmutable $now
    ): void {
        if (
            !$oldStartsAt->greaterThan(
                $now->addHours(self::FREE_NOTICE_HOURS)
            )
        ) {
            throw ValidationException::withMessages([
                'reservation' => (
                    'Le déplacement gratuit doit être demandé '
                    .'plus de 24 heures avant le rendez-vous.'
                ),
            ]);
        }

        $alreadyUsed = ReservationReschedule::query()
            ->where('salon_id', $reservation->salon_id)
            ->where('reservation_id', $reservation->id)
            ->where('source', 'client')
            ->where('was_free', true)
            ->exists();

        if ($alreadyUsed) {
            throw ValidationException::withMessages([
                'reservation' => (
                    'La modification gratuite de cette réservation '
                    .'a déjà été utilisée.'
                ),
            ]);
        }
    }

    private function requestedEmployeeId(mixed $expert): ?int
    {
        if (
            $expert === null
            || $expert === ''
            || $expert === 'dispo'
        ) {
            return null;
        }

        return (int) $expert;
    }

    private function timezone(Salon $salon): string
    {
        return (string) (
            data_get($salon->settings, 'timezone')
            ?: config('app.timezone', 'UTC')
        );
    }
}
