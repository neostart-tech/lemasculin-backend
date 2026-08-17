<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Reservation;
use App\Models\Salon;
use App\Models\Service;
use App\Support\PhoneNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublicReservationBookingService
{
    public function __construct(
        private readonly EmployeeAvailabilityService $availability,
        private readonly ReservationDepositService $deposits
    ) {
    }

    public function create(Salon $salon, array $data): Reservation
    {
        return DB::transaction(function () use (
            $salon,
            $data
        ): Reservation {
            $service = Service::query()
                ->where('salon_id', $salon->id)
                ->where('is_active', true)
                ->findOrFail($data['service_id']);

            $startsAt = $this->localStart(
                $salon,
                $data['date'],
                $data['time']
            );

            if ($startsAt->lessThanOrEqualTo(
                CarbonImmutable::now($startsAt->getTimezone())
            )) {
                throw ValidationException::withMessages([
                    'time' => 'Ce créneau est déjà passé.',
                ]);
            }

            $requestedEmployeeId = $this->requestedEmployeeId(
                $data['expert'] ?? null
            );

            $employee = $this->availability->lockAvailableEmployee(
                $salon,
                $service,
                $startsAt,
                $requestedEmployeeId
            );

            if (!$employee) {
                throw ValidationException::withMessages([
                    'time' => 'Aucun expert disponible pour ce créneau.',
                ]);
            }

            $defaultCategory = ClientCategory::query()->firstOrCreate(
                [
                    'salon_id' => $salon->id,
                    'name' => 'Standard',
                ],
                [
                    'description' => 'Clients réguliers',
                    'discount_percentage' => 0,
                    'color' => '#9a6642',
                ]
            );

            $phoneCountry = (
                isset($data['phone_country'])
                && is_string($data['phone_country'])
            )
                ? $data['phone_country']
                : null;

            $phoneNormalized = PhoneNormalizer::normalize(
                $data['tel'],
                $phoneCountry
            );

            /*
             * A canonical phone identity is safe for Client reuse only when
             * normalization succeeds. Legacy values remain compatible but
             * deliberately stay outside account-linking identity matching.
             */
            if ($phoneNormalized !== '') {
                $client = Client::query()->firstOrCreate(
                    [
                        'salon_id' => $salon->id,
                        'phone_normalized' => $phoneNormalized,
                    ],
                    [
                        'phone' => $phoneNormalized,
                        'first_name' => $data['nom'],
                        'last_name' => '',
                        'email' => null,
                        'email_normalized' => null,
                        'client_category_id' => $defaultCategory->id,
                    ]
                );
            } else {
                $client = Client::query()->firstOrCreate(
                    [
                        'salon_id' => $salon->id,
                        'phone' => $data['tel'],
                    ],
                    [
                        'phone_normalized' => null,
                        'first_name' => $data['nom'],
                        'last_name' => '',
                        'email' => null,
                        'email_normalized' => null,
                        'client_category_id' => $defaultCategory->id,
                    ]
                );
            }

            $applicationTimezone = (string) config(
                'app.timezone',
                'UTC'
            );

            $depositRequiredAmount = $this->deposits
                ->requiredAmount($salon, $service);

            return Reservation::query()->create([
                'salon_id' => $salon->id,
                'client_id' => $client->id,
                'service_id' => $service->id,
                'employee_id' => $employee->id,
                'scheduled_at' => $startsAt
                    ->setTimezone($applicationTimezone)
                    ->format('Y-m-d H:i:s'),
                'total_price' => $service->price,
                'deposit_required_amount' => $depositRequiredAmount,
                'deposit_paid_amount' => 0,
                'status' => 'pending',
                'notes' => 'Réservation web',
            ]);
        }, 3);
    }

    private function localStart(
        Salon $salon,
        string $date,
        string $time
    ): CarbonImmutable {
        $timezone = (string) (
            data_get($salon->settings, 'timezone')
            ?: config('app.timezone', 'UTC')
        );

        return CarbonImmutable::createFromFormat(
            'Y-m-d H:i',
            $date.' '.$time,
            $timezone
        );
    }

    private function requestedEmployeeId(mixed $expert): ?int
    {
        if ($expert === null || $expert === '' || $expert === 'dispo') {
            return null;
        }

        return (int) $expert;
    }
}
