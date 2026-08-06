<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addUserActiveStatus();

        if (!Schema::hasTable('password_reset_tokens')) {
            $this->createPasswordResetTokensTable();

            return;
        }

        $this->upgradeExistingPasswordResetTokensTable();
    }

    public function down(): void
    {
        /*
         * Rollback volontairement non destructif.
         *
         * La table password_reset_tokens peut être antérieure à cette
         * migration. Elle ne doit donc jamais être supprimée intégralement.
         */
        if (Schema::hasTable('password_reset_tokens')) {
            $this->dropForeignIfExists(
                'password_reset_tokens',
                'password_reset_tokens_salon_id_foreign'
            );

            $this->dropIndexIfExists(
                'password_reset_tokens',
                'password_reset_tokens_salon_created_index'
            );

            $this->dropIndexIfExists(
                'password_reset_tokens',
                'password_reset_tokens_salon_email_unique'
            );

            if (
                Schema::hasColumn(
                    'password_reset_tokens',
                    'salon_id'
                )
            ) {
                Schema::table(
                    'password_reset_tokens',
                    function (Blueprint $table): void {
                        $table->dropColumn('salon_id');
                    }
                );
            }

            /*
             * La colonne id est conservée. La supprimer imposerait de
             * restaurer email comme clé primaire, ce qui pourrait être
             * destructif si plusieurs salons ont utilisé la même adresse.
             */
        }

        if (Schema::hasColumn('users', 'active')) {
            $this->dropIndexIfExists(
                'users',
                'users_active_index'
            );

            Schema::table(
                'users',
                function (Blueprint $table): void {
                    $table->dropColumn('active');
                }
            );
        }
    }

    private function addUserActiveStatus(): void
    {
        if (Schema::hasColumn('users', 'active')) {
            return;
        }

        Schema::table(
            'users',
            function (Blueprint $table): void {
                $table
                    ->boolean('active')
                    ->default(true)
                    ->after('role')
                    ->index();
            }
        );
    }

    private function createPasswordResetTokensTable(): void
    {
        Schema::create(
            'password_reset_tokens',
            function (Blueprint $table): void {
                $table->id();

                $table
                    ->foreignId('salon_id')
                    ->constrained('salons')
                    ->cascadeOnDelete();

                $table->string('email');
                $table->string('token');
                $table->timestamp('created_at')->nullable();

                $table->unique(
                    ['salon_id', 'email'],
                    'password_reset_tokens_salon_email_unique'
                );

                $table->index(
                    ['salon_id', 'created_at'],
                    'password_reset_tokens_salon_created_index'
                );
            }
        );
    }

    private function upgradeExistingPasswordResetTokensTable(): void
    {
        /*
         * Les contraintes étrangères et les transactions nécessitent InnoDB.
         * La table historique observée sur le projet utilise MyISAM.
         */
        if (
            strcasecmp(
                (string) $this->tableEngine(
                    'password_reset_tokens'
                ),
                'InnoDB'
            ) !== 0
        ) {
            DB::statement(
                'ALTER TABLE `password_reset_tokens` ENGINE=InnoDB'
            );
        }

        $defaultSalonId = $this->defaultSalonId();

        if (
            !Schema::hasColumn(
                'password_reset_tokens',
                'salon_id'
            )
        ) {
            Schema::table(
                'password_reset_tokens',
                function (Blueprint $table): void {
                    $table
                        ->unsignedBigInteger('salon_id')
                        ->nullable()
                        ->first();
                }
            );
        }

        DB::table('password_reset_tokens')
            ->whereNull('salon_id')
            ->update([
                'salon_id' => $defaultSalonId,
            ]);

        DB::statement(
            'ALTER TABLE `password_reset_tokens` '
            .'MODIFY `salon_id` BIGINT UNSIGNED NOT NULL'
        );

        $this->ensureNumericPrimaryKey();
        $this->dropSingleEmailUniqueIndexes();
        $this->ensureTenantIndexes();
        $this->ensureSalonForeignKey();
    }

    private function ensureNumericPrimaryKey(): void
    {
        if (
            Schema::hasColumn(
                'password_reset_tokens',
                'id'
            )
        ) {
            return;
        }

        $primaryColumns = $this->primaryKeyColumns(
            'password_reset_tokens'
        );

        if ($primaryColumns === ['email']) {
            DB::statement(
                'ALTER TABLE `password_reset_tokens` '
                .'DROP PRIMARY KEY'
            );
        } elseif ($primaryColumns !== []) {
            throw new RuntimeException(
                'Unexpected primary key on password_reset_tokens: '
                .implode(',', $primaryColumns)
            );
        }

        DB::statement(
            'ALTER TABLE `password_reset_tokens` '
            .'ADD `id` BIGINT UNSIGNED NOT NULL '
            .'AUTO_INCREMENT PRIMARY KEY FIRST'
        );
    }

    private function ensureTenantIndexes(): void
    {
        if (
            !$this->indexExists(
                'password_reset_tokens',
                'password_reset_tokens_salon_email_unique'
            )
        ) {
            Schema::table(
                'password_reset_tokens',
                function (Blueprint $table): void {
                    $table->unique(
                        ['salon_id', 'email'],
                        'password_reset_tokens_salon_email_unique'
                    );
                }
            );
        }

        if (
            !$this->indexExists(
                'password_reset_tokens',
                'password_reset_tokens_salon_created_index'
            )
        ) {
            Schema::table(
                'password_reset_tokens',
                function (Blueprint $table): void {
                    $table->index(
                        ['salon_id', 'created_at'],
                        'password_reset_tokens_salon_created_index'
                    );
                }
            );
        }
    }

    private function ensureSalonForeignKey(): void
    {
        if (
            $this->foreignExists(
                'password_reset_tokens',
                'password_reset_tokens_salon_id_foreign'
            )
        ) {
            return;
        }

        Schema::table(
            'password_reset_tokens',
            function (Blueprint $table): void {
                $table
                    ->foreign(
                        'salon_id',
                        'password_reset_tokens_salon_id_foreign'
                    )
                    ->references('id')
                    ->on('salons')
                    ->cascadeOnDelete();
            }
        );
    }

    private function defaultSalonId(): int
    {
        $salonId = DB::table('salons')
            ->where('is_default', true)
            ->value('id')
            ?? DB::table('salons')
                ->orderBy('id')
                ->value('id');

        if (!$salonId) {
            throw new RuntimeException(
                'A salon is required for password reset tokens.'
            );
        }

        return (int) $salonId;
    }

    /**
     * Supprime uniquement les index uniques portant exclusivement sur email.
     */
    private function dropSingleEmailUniqueIndexes(): void
    {
        $indexes = DB::select(
            'SELECT INDEX_NAME AS index_name, '
            .'MIN(NON_UNIQUE) AS non_unique, '
            .'GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) '
            .'AS columns_list '
            .'FROM information_schema.statistics '
            .'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? '
            .'GROUP BY INDEX_NAME',
            [
                DB::connection()->getDatabaseName(),
                'password_reset_tokens',
            ]
        );

        foreach ($indexes as $index) {
            $name = (string) $index->index_name;
            $nonUnique = (int) $index->non_unique;
            $columns = (string) $index->columns_list;

            if (
                $name === 'PRIMARY'
                || $nonUnique !== 0
                || $columns !== 'email'
            ) {
                continue;
            }

            $this->dropIndexIfExists(
                'password_reset_tokens',
                $name
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function primaryKeyColumns(
        string $table
    ): array {
        $rows = DB::select(
            'SELECT COLUMN_NAME AS column_name '
            .'FROM information_schema.statistics '
            .'WHERE TABLE_SCHEMA = ? '
            .'AND TABLE_NAME = ? '
            ."AND INDEX_NAME = 'PRIMARY' "
            .'ORDER BY SEQ_IN_INDEX',
            [
                DB::connection()->getDatabaseName(),
                $table,
            ]
        );

        return array_map(
            static fn (object $row): string =>
                (string) $row->column_name,
            $rows
        );
    }

    private function tableEngine(
        string $table
    ): ?string {
        return DB::table('information_schema.tables')
            ->where(
                'table_schema',
                DB::connection()->getDatabaseName()
            )
            ->where('table_name', $table)
            ->value('engine');
    }

    private function indexExists(
        string $table,
        string $index
    ): bool {
        return DB::table('information_schema.statistics')
            ->where(
                'table_schema',
                DB::connection()->getDatabaseName()
            )
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }

    private function foreignExists(
        string $table,
        string $constraint
    ): bool {
        return DB::table(
            'information_schema.table_constraints'
        )
            ->where(
                'constraint_schema',
                DB::connection()->getDatabaseName()
            )
            ->where('table_name', $table)
            ->where('constraint_name', $constraint)
            ->where(
                'constraint_type',
                'FOREIGN KEY'
            )
            ->exists();
    }

    private function dropIndexIfExists(
        string $table,
        string $index
    ): void {
        if (!$this->indexExists($table, $index)) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE `%s` DROP INDEX `%s`',
            str_replace('`', '``', $table),
            str_replace('`', '``', $index)
        ));
    }

    private function dropForeignIfExists(
        string $table,
        string $constraint
    ): void {
        if (!$this->foreignExists($table, $constraint)) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE `%s` DROP FOREIGN KEY `%s`',
            str_replace('`', '``', $table),
            str_replace('`', '``', $constraint)
        ));
    }
};
