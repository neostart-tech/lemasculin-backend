<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!DB::connection()->pretending()) {
            $this->assertRequiredTablesExist();
            $this->assertTransactionReferencesAreUnique();
            $this->assertOrdersHaveSalon();
        }

        DB::statement(
            "ALTER TABLE `payments` "
            ."MODIFY `status` "
            ."ENUM('paid','pending','failed','refunded') "
            ."NOT NULL DEFAULT 'pending'"
        );

        Schema::table('payments', function (Blueprint $table): void {
            $table->unique(
                'transaction_id',
                'payments_transaction_id_unique'
            );
        });

        DB::statement(
            "ALTER TABLE `orders` "
            ."MODIFY `salon_id` BIGINT UNSIGNED NOT NULL"
        );
    }

    public function down(): void
    {
        DB::statement(
            "ALTER TABLE `orders` "
            ."MODIFY `salon_id` BIGINT UNSIGNED NULL"
        );

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique(
                'payments_transaction_id_unique'
            );
        });

        DB::statement(
            "ALTER TABLE `payments` "
            ."MODIFY `status` "
            ."ENUM('paid','pending','failed','refunded') "
            ."NOT NULL DEFAULT 'paid'"
        );
    }

    private function assertRequiredTablesExist(): void
    {
        foreach (['payments', 'orders'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new LogicException(
                    "Required table [{$table}] is missing."
                );
            }
        }
    }

    private function assertTransactionReferencesAreUnique(): void
    {
        $duplicates = DB::table('payments')
            ->whereNotNull('transaction_id')
            ->select('transaction_id')
            ->groupBy('transaction_id')
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new LogicException(
                'Duplicate payment transaction references exist.'
            );
        }
    }

    private function assertOrdersHaveSalon(): void
    {
        if (
            DB::table('orders')
                ->whereNull('salon_id')
                ->exists()
        ) {
            throw new LogicException(
                'Orders without salon_id exist.'
            );
        }
    }
};
