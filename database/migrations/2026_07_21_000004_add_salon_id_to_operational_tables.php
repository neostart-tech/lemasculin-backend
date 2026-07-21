<?php

use App\Models\Salon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = [
        'payments',
        'orders',
        'stock_items',
        'stock_movements',
        'daily_accounts',
        'reports',
        'subscriptions',
    ];

    public function up(): void
    {
        $defaultSalonId = Salon::query()
            ->where('slug', config('salons.default_slug'))
            ->value('id')
            ?? Salon::query()->where('is_default', true)->value('id');

        if (!$defaultSalonId) {
            throw new RuntimeException(
                'Default salon is required before assigning operational data.'
            );
        }

        foreach ($this->tables as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            if (!Schema::hasColumn($tableName, 'salon_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->unsignedBigInteger('salon_id')->nullable()->after('id');
                    $table->index('salon_id', $tableName.'_salon_id_index');
                });
            }

            DB::table($tableName)
                ->whereNull('salon_id')
                ->update(['salon_id' => $defaultSalonId]);
        }

        $this->replaceUniqueIndex(
            'daily_accounts',
            'daily_accounts_date_unique',
            ['salon_id', 'date'],
            'daily_accounts_salon_date_unique'
        );

        $this->replaceUniqueIndex(
            'stock_items',
            'stock_items_sku_unique',
            ['salon_id', 'sku'],
            'stock_items_salon_sku_unique'
        );

        $this->replaceUniqueIndex(
            'orders',
            'orders_reference_unique',
            ['salon_id', 'reference'],
            'orders_salon_reference_unique'
        );
    }

    public function down(): void
    {
        $this->replaceUniqueIndex(
            'orders',
            'orders_salon_reference_unique',
            ['reference'],
            'orders_reference_unique'
        );

        $this->replaceUniqueIndex(
            'stock_items',
            'stock_items_salon_sku_unique',
            ['sku'],
            'stock_items_sku_unique'
        );

        $this->replaceUniqueIndex(
            'daily_accounts',
            'daily_accounts_salon_date_unique',
            ['date'],
            'daily_accounts_date_unique'
        );

        foreach (array_reverse($this->tables) as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'salon_id')) {
                continue;
            }

            $this->dropIndexIfExists($tableName, $tableName.'_salon_id_index');

            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('salon_id');
            });
        }
    }

    private function replaceUniqueIndex(
        string $table,
        string $oldIndex,
        array $columns,
        string $newIndex
    ): void {
        if (!Schema::hasTable($table)) {
            return;
        }

        $this->dropIndexIfExists($table, $oldIndex);

        if (!$this->indexExists($table, $newIndex)) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $newIndex) {
                $blueprint->unique($columns, $newIndex);
            });
        }
    }

    private function dropIndexIfExists(string $table, string $index): void
    {
        if (!$this->indexExists($table, $index)) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE `%s` DROP INDEX `%s`',
            str_replace('`', '``', $table),
            str_replace('`', '``', $index)
        ));
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }
};
