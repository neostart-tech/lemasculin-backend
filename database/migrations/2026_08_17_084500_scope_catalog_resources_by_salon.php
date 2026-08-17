<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $defaultSalonId = DB::table('salons')
            ->where(
                'slug',
                config(
                    'salons.default_slug',
                    'le-masculin'
                )
            )
            ->value('id')
            ?? DB::table('salons')
                ->where('is_default', true)
                ->orderBy('id')
                ->value('id');

        if (!$defaultSalonId) {
            throw new \RuntimeException(
                'Default salon is required before '
                .'catalog tenant migration.'
            );
        }

        foreach ([
            'product_categories',
            'service_categories',
            'subscription_plans',
        ] as $tableName) {
            Schema::table(
                $tableName,
                function (Blueprint $table): void {
                    $table->unsignedBigInteger(
                        'salon_id'
                    )
                        ->nullable()
                        ->after('id');
                }
            );

            DB::table($tableName)
                ->whereNull('salon_id')
                ->update([
                    'salon_id' => $defaultSalonId,
                ]);

            if (
                DB::table($tableName)
                    ->whereNull('salon_id')
                    ->exists()
            ) {
                throw new \RuntimeException(
                    'Unable to backfill salon_id for '
                    .$tableName
                );
            }

            Schema::table(
                $tableName,
                function (Blueprint $table): void {
                    $table->unsignedBigInteger(
                        'salon_id'
                    )
                        ->nullable(false)
                        ->change();
                }
            );
        }

        Schema::table(
            'product_categories',
            function (Blueprint $table): void {
                $table->dropUnique(
                    'product_categories_name_unique'
                );

                $table->unique(
                    ['salon_id', 'name'],
                    'product_categories_salon_name_unique'
                );

                $table->foreign('salon_id')
                    ->references('id')
                    ->on('salons')
                    ->cascadeOnDelete();
            }
        );

        Schema::table(
            'service_categories',
            function (Blueprint $table): void {
                $table->index(
                    [
                        'salon_id',
                        'is_active',
                        'order_index',
                    ],
                    'service_categories_salon_active_order_index'
                );

                $table->foreign('salon_id')
                    ->references('id')
                    ->on('salons')
                    ->cascadeOnDelete();
            }
        );

        Schema::table(
            'subscription_plans',
            function (Blueprint $table): void {
                $table->index(
                    ['salon_id', 'is_active'],
                    'subscription_plans_salon_active_index'
                );

                $table->foreign('salon_id')
                    ->references('id')
                    ->on('salons')
                    ->cascadeOnDelete();
            }
        );
    }

    public function down(): void
    {
        $duplicateName = DB::table(
            'product_categories'
        )
            ->select(
                'name',
                DB::raw('COUNT(*) AS aggregate')
            )
            ->groupBy('name')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicateName) {
            throw new \RuntimeException(
                'Cannot rollback catalog tenant migration '
                .'while product category names are duplicated '
                .'across salons.'
            );
        }

        Schema::table(
            'product_categories',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'salon_id',
                ]);

                $table->dropUnique(
                    'product_categories_salon_name_unique'
                );

                $table->dropColumn('salon_id');

                $table->unique(
                    'name',
                    'product_categories_name_unique'
                );
            }
        );

        Schema::table(
            'service_categories',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'salon_id',
                ]);

                $table->dropIndex(
                    'service_categories_salon_active_order_index'
                );

                $table->dropColumn('salon_id');
            }
        );

        Schema::table(
            'subscription_plans',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'salon_id',
                ]);

                $table->dropIndex(
                    'subscription_plans_salon_active_index'
                );

                $table->dropColumn('salon_id');
            }
        );
    }
};
