<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REQUIRED_TABLES = [
        'employees',
        'services',
        'employee_service',
        'employee_working_hours',
    ];

    public function up(): void
    {
        foreach (self::REQUIRED_TABLES as $tableName) {
            if (!Schema::hasTable($tableName)) {
                throw new \RuntimeException(
                    sprintf(
                        'Required table "%s" does not exist.',
                        $tableName
                    )
                );
            }
        }

        DB::transaction(function (): void {
            $timestamp = now()->format('Y-m-d H:i:s');

            $employees = DB::table('employees')
                ->select([
                    'id',
                    'salon_id',
                ])
                ->where('is_active', true)
                ->orderBy('id')
                ->get();

            foreach ($employees as $employee) {
                $employeeId = (int) $employee->id;
                $salonId = (int) $employee->salon_id;

                $this->backfillServices(
                    $employeeId,
                    $salonId,
                    $timestamp
                );

                $this->backfillWorkingHours(
                    $employeeId,
                    $salonId,
                    $timestamp
                );
            }
        });
    }

    public function down(): void
    {
        /*
         * Aucune suppression automatique.
         *
         * Après la migration, ces données peuvent être modifiées par
         * l'administration. Les supprimer lors d'un rollback risquerait
         * donc d'effacer une configuration métier devenue légitime.
         */
    }

    private function backfillServices(
        int $employeeId,
        int $salonId,
        string $timestamp
    ): void {
        /*
         * Une configuration même partielle est considérée comme volontaire.
         * La migration ne complète que les employés encore non configurés.
         */
        $alreadyConfigured = DB::table('employee_service')
            ->where('employee_id', $employeeId)
            ->exists();

        if ($alreadyConfigured) {
            return;
        }

        $serviceIds = DB::table('services')
            ->where('salon_id', $salonId)
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id');

        $rows = $serviceIds
            ->map(
                static fn ($serviceId): array => [
                    'salon_id' => $salonId,
                    'employee_id' => $employeeId,
                    'service_id' => (int) $serviceId,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]
            )
            ->all();

        if ($rows !== []) {
            DB::table('employee_service')->insertOrIgnore($rows);
        }
    }

    private function backfillWorkingHours(
        int $employeeId,
        int $salonId,
        string $timestamp
    ): void {
        $alreadyConfigured = DB::table('employee_working_hours')
            ->where('employee_id', $employeeId)
            ->exists();

        if ($alreadyConfigured) {
            return;
        }

        $rows = [];

        /*
         * Le contrôleur historique proposait les créneaux de 09:00 à 19:00
         * tous les jours. Ces valeurs assurent la compatibilité immédiate.
         */
        foreach (range(1, 7) as $dayOfWeek) {
            $rows[] = [
                'salon_id' => $salonId,
                'employee_id' => $employeeId,
                'day_of_week' => $dayOfWeek,
                'start_time' => '09:00:00',
                'end_time' => '19:00:00',
                'is_active' => true,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        DB::table('employee_working_hours')->insertOrIgnore($rows);
    }
};
