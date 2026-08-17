<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $defaultSalonId = $this->defaultSalonId();

        Schema::table(
            'client_categories',
            function (Blueprint $table): void {
                $table->foreignId('salon_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('salons')
                    ->cascadeOnDelete();
            }
        );

        /*
         * Historical ClientCategory rows were global.
         *
         * A category can therefore already be referenced by clients from
         * several salons. The original row is kept for the first salon and a
         * clone is created for each additional salon. Only clients from that
         * salon are repointed to the clone.
         */
        foreach (
            DB::table('client_categories')
                ->orderBy('id')
                ->get()
            as $category
        ) {
            $salonIds = DB::table('clients')
                ->where('client_category_id', $category->id)
                ->whereNotNull('salon_id')
                ->distinct()
                ->orderBy('salon_id')
                ->pluck('salon_id')
                ->map(
                    static fn ($id): int => (int) $id
                )
                ->values();

            if ($salonIds->isEmpty()) {
                DB::table('client_categories')
                    ->where('id', $category->id)
                    ->update([
                        'salon_id' => $defaultSalonId,
                    ]);

                continue;
            }

            $primarySalonId = (int) $salonIds->first();

            DB::table('client_categories')
                ->where('id', $category->id)
                ->update([
                    'salon_id' => $primarySalonId,
                ]);

            foreach (
                $salonIds->slice(1)
                as $additionalSalonId
            ) {
                $cloneId = DB::table(
                    'client_categories'
                )->insertGetId([
                    'salon_id' => (int) $additionalSalonId,
                    'name' => $category->name,
                    'description' => $category->description,
                    'color' => $category->color,
                    'discount_percentage' => (
                        $category->discount_percentage
                    ),
                    'created_at' => (
                        $category->created_at
                        ?? now()
                    ),
                    'updated_at' => now(),
                ]);

                DB::table('clients')
                    ->where(
                        'client_category_id',
                        $category->id
                    )
                    ->where(
                        'salon_id',
                        (int) $additionalSalonId
                    )
                    ->update([
                        'client_category_id' => $cloneId,
                    ]);
            }
        }

        $this->assertCategoryBackfillIsSafe();

        Schema::table(
            'client_categories',
            function (Blueprint $table): void {
                $table->unsignedBigInteger('salon_id')
                    ->nullable(false)
                    ->change();

                $table->unique(
                    ['salon_id', 'name'],
                    'client_categories_salon_name_unique'
                );
            }
        );

        Schema::table(
            'alerts',
            function (Blueprint $table): void {
                $table->foreignId('salon_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('salons')
                    ->cascadeOnDelete();
            }
        );

        /*
         * Existing client-linked alerts inherit the client's salon.
         * Historical global alerts without client context fall back to the
         * historical/default salon. The current audited database contains no
         * alert rows, but this keeps the migration safe for other deployments.
         */
        foreach (
            DB::table('alerts')
                ->select(['id', 'client_id'])
                ->orderBy('id')
                ->get()
            as $alert
        ) {
            $salonId = null;

            if ($alert->client_id !== null) {
                $salonId = DB::table('clients')
                    ->where('id', $alert->client_id)
                    ->value('salon_id');
            }

            DB::table('alerts')
                ->where('id', $alert->id)
                ->update([
                    'salon_id' => (
                        $salonId !== null
                            ? (int) $salonId
                            : $defaultSalonId
                    ),
                ]);
        }

        $this->assertAlertBackfillIsSafe();

        Schema::table(
            'alerts',
            function (Blueprint $table): void {
                $table->unsignedBigInteger('salon_id')
                    ->nullable(false)
                    ->change();

                $table->index(
                    [
                        'salon_id',
                        'read_at',
                        'created_at',
                    ],
                    'alerts_salon_read_created_index'
                );
            }
        );
    }

    public function down(): void
    {
        /*
         * Category clones are intentionally not merged on rollback. Re-merging
         * could silently destroy tenant-specific edits. Client references stay
         * valid after salon_id is removed from the category table.
         */
        if (
            Schema::hasColumn(
                'alerts',
                'salon_id'
            )
        ) {
            Schema::table(
                'alerts',
                function (Blueprint $table): void {
                    /*
                     * MySQL may reuse the composite index beginning with
                     * salon_id for the foreign key. Drop the FK first, then
                     * the application index, then the column.
                     */
                    $table->dropForeign([
                        'salon_id',
                    ]);

                    $table->dropIndex(
                        'alerts_salon_read_created_index'
                    );

                    $table->dropColumn(
                        'salon_id'
                    );
                }
            );
        }

        if (
            Schema::hasColumn(
                'client_categories',
                'salon_id'
            )
        ) {
            Schema::table(
                'client_categories',
                function (Blueprint $table): void {
                    /*
                     * Release the salon foreign key before dropping the
                     * composite unique index that may satisfy its index
                     * requirement on MySQL.
                     */
                    $table->dropForeign([
                        'salon_id',
                    ]);

                    $table->dropUnique(
                        'client_categories_salon_name_unique'
                    );

                    $table->dropColumn(
                        'salon_id'
                    );
                }
            );
        }
    }

    private function defaultSalonId(): int
    {
        if (!Schema::hasTable('salons')) {
            throw new RuntimeException(
                'The salons table is required before Step 5K28.'
            );
        }

        $configuredSlug = (string) config(
            'salons.default_slug',
            'le-masculin'
        );

        $salonId = DB::table('salons')
            ->where('slug', $configuredSlug)
            ->where('is_active', true)
            ->value('id')
            ?? DB::table('salons')
                ->where('is_default', true)
                ->where('is_active', true)
                ->orderBy('id')
                ->value('id')
            ?? DB::table('salons')
                ->where('is_active', true)
                ->orderBy('id')
                ->value('id');

        if ($salonId === null) {
            throw new RuntimeException(
                'At least one active salon is required before Step 5K28.'
            );
        }

        return (int) $salonId;
    }

    private function assertCategoryBackfillIsSafe(): void
    {
        if (
            DB::table('client_categories')
                ->whereNull('salon_id')
                ->exists()
        ) {
            throw new RuntimeException(
                'Client category tenant backfill left null salon_id values.'
            );
        }

        $invalidSalon = DB::table(
            'client_categories as categories'
        )
            ->leftJoin(
                'salons',
                'salons.id',
                '=',
                'categories.salon_id'
            )
            ->whereNull('salons.id')
            ->exists();

        if ($invalidSalon) {
            throw new RuntimeException(
                'Client category tenant backfill produced an invalid salon.'
            );
        }

        $duplicate = DB::table('client_categories')
            ->selectRaw(
                'salon_id, name, COUNT(*) AS aggregate'
            )
            ->groupBy('salon_id', 'name')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicate) {
            throw new RuntimeException(
                'Duplicate client category name exists inside one salon.'
            );
        }

        $crossTenantReference = DB::table(
            'clients as clients'
        )
            ->join(
                'client_categories as categories',
                'categories.id',
                '=',
                'clients.client_category_id'
            )
            ->whereColumn(
                'clients.salon_id',
                '!=',
                'categories.salon_id'
            )
            ->exists();

        if ($crossTenantReference) {
            throw new RuntimeException(
                'At least one client still references a foreign category.'
            );
        }
    }

    private function assertAlertBackfillIsSafe(): void
    {
        if (
            DB::table('alerts')
                ->whereNull('salon_id')
                ->exists()
        ) {
            throw new RuntimeException(
                'Alert tenant backfill left null salon_id values.'
            );
        }

        $invalidSalon = DB::table('alerts as alerts')
            ->leftJoin(
                'salons',
                'salons.id',
                '=',
                'alerts.salon_id'
            )
            ->whereNull('salons.id')
            ->exists();

        if ($invalidSalon) {
            throw new RuntimeException(
                'Alert tenant backfill produced an invalid salon.'
            );
        }

        $foreignClient = DB::table('alerts as alerts')
            ->join(
                'clients',
                'clients.id',
                '=',
                'alerts.client_id'
            )
            ->whereColumn(
                'alerts.salon_id',
                '!=',
                'clients.salon_id'
            )
            ->exists();

        if ($foreignClient) {
            throw new RuntimeException(
                'At least one alert references a client from another salon.'
            );
        }
    }
};
