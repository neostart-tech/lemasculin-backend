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
        $defaultSalonId = Salon::query()
            ->where('slug', config('salons.default_slug'))
            ->value('id')
            ?? Salon::query()->where('is_default', true)->value('id');

        if (!$defaultSalonId) {
            throw new \RuntimeException(
                'Default salon is required before assigning referral data.'
            );
        }

        Schema::table('referrals', function (Blueprint $table) {
            $table->unsignedBigInteger('origin_salon_id')
                ->nullable()
                ->after('id');
            $table->unsignedBigInteger('conversion_salon_id')
                ->nullable()
                ->after('origin_salon_id');
            $table->index('origin_salon_id', 'referrals_origin_salon_id_index');
            $table->index(
                'conversion_salon_id',
                'referrals_conversion_salon_id_index'
            );
        });

        DB::table('referrals')
            ->leftJoin('clients as referrers', 'referrers.id', '=', 'referrals.referrer_id')
            ->whereNull('referrals.origin_salon_id')
            ->update([
                'referrals.origin_salon_id' => DB::raw(
                    'COALESCE(referrers.salon_id, '.(int) $defaultSalonId.')'
                ),
            ]);

        DB::table('referrals')
            ->leftJoin('clients as referrees', 'referrees.id', '=', 'referrals.referree_id')
            ->where('referrals.status', 'completed')
            ->whereNull('referrals.conversion_salon_id')
            ->update([
                'referrals.conversion_salon_id' => DB::raw(
                    'COALESCE(referrees.salon_id, referrals.origin_salon_id)'
                ),
            ]);
    }

    public function down(): void
    {
        Schema::table('referrals', function (Blueprint $table) {
            $table->dropIndex('referrals_conversion_salon_id_index');
            $table->dropIndex('referrals_origin_salon_id_index');
            $table->dropColumn([
                'conversion_salon_id',
                'origin_salon_id',
            ]);
        });
    }
};
