<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private array $tables = [
        'posts',
        'testimonials',
        'site_pages',
        'site_settings',
    ];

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
                .'site content tenant migration.'
            );
        }

        foreach ($this->tables as $tableName) {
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

            /*
             * Historical CMS/configuration content belongs to the original
             * Le Masculin site only. Do not clone it into Sab Esthetic.
             */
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
            'posts',
            function (Blueprint $table): void {
                $table->dropUnique(
                    'posts_slug_unique'
                );

                $table->unique(
                    ['salon_id', 'slug'],
                    'posts_salon_slug_unique'
                );

                $table->index(
                    [
                        'salon_id',
                        'is_published',
                        'published_at',
                    ],
                    'posts_salon_publish_index'
                );

                $table->foreign('salon_id')
                    ->references('id')
                    ->on('salons')
                    ->cascadeOnDelete();
            }
        );

        Schema::table(
            'testimonials',
            function (Blueprint $table): void {
                $table->index(
                    [
                        'salon_id',
                        'is_active',
                        'created_at',
                    ],
                    'testimonials_salon_active_created_index'
                );

                $table->foreign('salon_id')
                    ->references('id')
                    ->on('salons')
                    ->cascadeOnDelete();
            }
        );

        Schema::table(
            'site_pages',
            function (Blueprint $table): void {
                $table->dropUnique(
                    'site_pages_slug_unique'
                );

                $table->unique(
                    ['salon_id', 'slug'],
                    'site_pages_salon_slug_unique'
                );

                $table->index(
                    ['salon_id', 'is_active'],
                    'site_pages_salon_active_index'
                );

                $table->foreign('salon_id')
                    ->references('id')
                    ->on('salons')
                    ->cascadeOnDelete();
            }
        );

        Schema::table(
            'site_settings',
            function (Blueprint $table): void {
                $table->dropUnique(
                    'site_settings_key_unique'
                );

                $table->unique(
                    ['salon_id', 'key'],
                    'site_settings_salon_key_unique'
                );

                $table->index(
                    ['salon_id', 'group'],
                    'site_settings_salon_group_index'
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
        $this->assertLegacyUniquenessCanBeRestored();

        Schema::table(
            'posts',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'salon_id',
                ]);

                $table->dropUnique(
                    'posts_salon_slug_unique'
                );

                $table->dropIndex(
                    'posts_salon_publish_index'
                );

                $table->dropColumn('salon_id');

                $table->unique(
                    'slug',
                    'posts_slug_unique'
                );
            }
        );

        Schema::table(
            'testimonials',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'salon_id',
                ]);

                $table->dropIndex(
                    'testimonials_salon_active_created_index'
                );

                $table->dropColumn('salon_id');
            }
        );

        Schema::table(
            'site_pages',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'salon_id',
                ]);

                $table->dropUnique(
                    'site_pages_salon_slug_unique'
                );

                $table->dropIndex(
                    'site_pages_salon_active_index'
                );

                $table->dropColumn('salon_id');

                $table->unique(
                    'slug',
                    'site_pages_slug_unique'
                );
            }
        );

        Schema::table(
            'site_settings',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'salon_id',
                ]);

                $table->dropUnique(
                    'site_settings_salon_key_unique'
                );

                $table->dropIndex(
                    'site_settings_salon_group_index'
                );

                $table->dropColumn('salon_id');

                $table->unique(
                    'key',
                    'site_settings_key_unique'
                );
            }
        );
    }

    private function assertLegacyUniquenessCanBeRestored(): void
    {
        foreach ([
            ['posts', 'slug'],
            ['site_pages', 'slug'],
            ['site_settings', 'key'],
        ] as [$table, $column]) {
            $duplicate = DB::table($table)
                ->select(
                    $column,
                    DB::raw('COUNT(*) AS aggregate')
                )
                ->groupBy($column)
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($duplicate) {
                throw new \RuntimeException(
                    'Cannot rollback site content tenant '
                    .'migration while '.$table.'.'.$column
                    .' contains cross-salon duplicates.'
                );
            }
        }
    }
};
