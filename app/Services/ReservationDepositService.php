<?php

namespace App\Services;

use App\Models\Salon;
use App\Models\Service;
use Illuminate\Support\Facades\DB;

class ReservationDepositService
{
    public function configuration(Salon $salon): array
    {
        $enabled = filter_var(
            data_get($salon->settings, 'deposit_enabled', false),
            FILTER_VALIDATE_BOOL
        );

        $amount = max(
            0,
            (float) data_get(
                $salon->settings,
                'deposit_amount',
                0
            )
        );

        return [
            'deposit_enabled' => $enabled,
            'deposit_amount' => round($amount, 2),
            'currency' => (string) (
                data_get($salon->settings, 'currency')
                ?: 'XOF'
            ),
        ];
    }

    public function update(
        Salon $salon,
        bool $enabled,
        float $amount
    ): array {
        return DB::transaction(function () use (
            $salon,
            $enabled,
            $amount
        ): array {
            $lockedSalon = Salon::query()
                ->lockForUpdate()
                ->findOrFail($salon->id);

            $settings = $lockedSalon->settings ?? [];
            $settings['deposit_enabled'] = $enabled;
            $settings['deposit_amount'] = round(
                max(0, $amount),
                2
            );

            $lockedSalon->update([
                'settings' => $settings,
            ]);

            $salon->setRawAttributes(
                $lockedSalon->getAttributes(),
                true
            );

            return $this->configuration($lockedSalon);
        }, 3);
    }

    public function requiredAmount(
        Salon $salon,
        Service $service
    ): string {
        $configuration = $this->configuration($salon);

        if (!$configuration['deposit_enabled']) {
            return '0.00';
        }

        $required = min(
            (float) $configuration['deposit_amount'],
            (float) $service->price
        );

        return number_format(
            max(0, $required),
            2,
            '.',
            ''
        );
    }
}
