<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('clients')
            ->select(
                'user_id',
                DB::raw('COUNT(*) AS aggregate')
            )
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicates) {
            throw new \RuntimeException(
                'Cannot enforce unique Client/User links: '
                .'at least one user_id is linked to multiple clients.'
            );
        }

        Schema::table(
            'clients',
            function (Blueprint $table): void {
                $table->unique(
                    'user_id',
                    'clients_user_id_unique'
                );
            }
        );
    }

    public function down(): void
    {
        /*
         * MySQL can bind the existing clients.user_id foreign key to the
         * unique index added by this migration. Dropping that index directly
         * may therefore fail even though another user_id index exists.
         *
         * Temporarily remove the foreign key, drop only this migration's
         * unique constraint, then restore the original nullable relation.
         */
        Schema::table(
            'clients',
            function (Blueprint $table): void {
                $table->dropForeign([
                    'user_id',
                ]);
            }
        );

        Schema::table(
            'clients',
            function (Blueprint $table): void {
                $table->dropUnique(
                    'clients_user_id_unique'
                );
            }
        );

        Schema::table(
            'clients',
            function (Blueprint $table): void {
                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        );
    }
};
