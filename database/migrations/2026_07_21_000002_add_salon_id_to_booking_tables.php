<?php

use App\Models\Salon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $salonId = Salon::query()
            ->where('slug', config('salons.default_slug'))
            ->value('id')
            ?? Salon::query()->where('is_default', true)->value('id');

        if (!$salonId) {
            throw new RuntimeException('Default salon is required before assigning booking data.');
        }

        foreach (['services', 'employees', 'reservations'] as $tableName) {
            if (!Schema::hasColumn($tableName, 'salon_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->unsignedBigInteger('salon_id')->nullable()->after('id');
                    $table->index('salon_id', $tableName.'_salon_id_index');
                });
            }

            DB::table($tableName)
                ->whereNull('salon_id')
                ->update(['salon_id' => $salonId]);
        }
    }

    public function down(): void
    {
        foreach (['reservations', 'employees', 'services'] as $tableName) {
            if (Schema::hasColumn($tableName, 'salon_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->dropIndex($tableName.'_salon_id_index');
                    $table->dropColumn('salon_id');
                });
            }
        }
    }
};
