<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tables qui doivent supporter les transactions nécessaires
     * à la gestion des employés, des créneaux et des réservations.
     */
    private const INNODB_TABLES = [
        'users',
        'clients',
        'employees',
        'services',
        'reservations',
        'payments',
        'employee_permissions',
        'employee_access_logs',
    ];

    /**
     * Tables utilisées comme parents dans les contraintes multi-salons.
     */
    private const TENANT_PARENT_INDEXES = [
        'users' => 'users_id_salon_unique',
        'employees' => 'employees_id_salon_unique',
        'services' => 'services_id_salon_unique',
    ];

    public function up(): void
    {
        /*
         * Toutes les vérifications sont effectuées avant les ALTER TABLE.
         * Les opérations DDL MySQL provoquent des validations implicites
         * et ne doivent pas commencer sur des données incohérentes.
         */
        $this->assertSalonDataIsValid();

        foreach (self::INNODB_TABLES as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            if (strcasecmp((string) $this->engineFor($tableName), 'InnoDB') === 0) {
                continue;
            }

            DB::statement(
                sprintf(
                    'ALTER TABLE `%s` ENGINE=InnoDB',
                    str_replace('`', '``', $tableName)
                )
            );
        }

        foreach (self::TENANT_PARENT_INDEXES as $tableName => $indexName) {
            DB::statement(
                sprintf(
                    'ALTER TABLE `%s` MODIFY `salon_id` BIGINT UNSIGNED NOT NULL',
                    str_replace('`', '``', $tableName)
                )
            );

            if ($this->indexExists($tableName, $indexName)) {
                continue;
            }

            Schema::table(
                $tableName,
                function (Blueprint $table) use ($indexName): void {
                    /*
                     * Cet index permet aux nouvelles tables de référencer
                     * simultanément une ressource et son salon.
                     */
                    $table->unique(['id', 'salon_id'], $indexName);
                }
            );
        }
    }

    public function down(): void
    {
        /*
         * Les tables restent volontairement en InnoDB.
         * Revenir à MyISAM supprimerait les transactions et compromettrait
         * les futures contraintes de réservation.
         */
        foreach (array_reverse(self::TENANT_PARENT_INDEXES, true) as $tableName => $indexName) {
            if ($this->indexExists($tableName, $indexName)) {
                Schema::table(
                    $tableName,
                    function (Blueprint $table) use ($indexName): void {
                        $table->dropUnique($indexName);
                    }
                );
            }

            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'salon_id')) {
                DB::statement(
                    sprintf(
                        'ALTER TABLE `%s` MODIFY `salon_id` BIGINT UNSIGNED NULL',
                        str_replace('`', '``', $tableName)
                    )
                );
            }
        }
    }

    private function assertSalonDataIsValid(): void
    {
        foreach (array_keys(self::TENANT_PARENT_INDEXES) as $tableName) {
            if (!Schema::hasTable($tableName)) {
                throw new \RuntimeException(
                    sprintf('Required table "%s" does not exist.', $tableName)
                );
            }

            if (!Schema::hasColumn($tableName, 'salon_id')) {
                throw new \RuntimeException(
                    sprintf('Required column "%s.salon_id" does not exist.', $tableName)
                );
            }

            $nullSalonCount = DB::table($tableName)
                ->whereNull('salon_id')
                ->count();

            if ($nullSalonCount > 0) {
                throw new \RuntimeException(
                    sprintf(
                        'Table "%s" contains %d row(s) without salon_id.',
                        $tableName,
                        $nullSalonCount
                    )
                );
            }

            $invalidSalonCount = DB::table($tableName . ' as resource')
                ->leftJoin('salons', 'salons.id', '=', 'resource.salon_id')
                ->whereNull('salons.id')
                ->count();

            if ($invalidSalonCount > 0) {
                throw new \RuntimeException(
                    sprintf(
                        'Table "%s" contains %d row(s) with an invalid salon_id.',
                        $tableName,
                        $invalidSalonCount
                    )
                );
            }
        }
    }

    private function engineFor(string $tableName): ?string
    {
        return DB::table('information_schema.tables')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $tableName)
            ->value('engine');
    }

    private function indexExists(string $tableName, string $indexName): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $tableName)
            ->where('index_name', $indexName)
            ->exists();
    }
};
