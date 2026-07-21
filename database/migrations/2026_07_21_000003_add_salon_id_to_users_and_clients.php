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
            throw new RuntimeException('Default salon is required before assigning users and clients.');
        }

        if (!Schema::hasColumn('users', 'salon_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('salon_id')->nullable()->after('id');
                $table->index('salon_id', 'users_salon_id_index');
            });
        }

        DB::table('users')
            ->whereNull('salon_id')
            ->update(['salon_id' => $defaultSalonId]);

        if (!Schema::hasColumn('clients', 'salon_id')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->unsignedBigInteger('salon_id')->nullable()->after('id');
                $table->index('salon_id', 'clients_salon_id_index');
            });
        }

        DB::table('clients')
            ->whereNull('salon_id')
            ->update(['salon_id' => $defaultSalonId]);

        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_phone_unique');
            $table->unique(['salon_id', 'phone'], 'employees_salon_phone_unique');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique('clients_email_unique');
            $table->dropUnique('clients_phone_unique');
            $table->unique(['salon_id', 'email'], 'clients_salon_email_unique');
            $table->unique(['salon_id', 'phone'], 'clients_salon_phone_unique');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_salon_phone_unique');
            $table->unique('phone', 'employees_phone_unique');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique('clients_salon_email_unique');
            $table->dropUnique('clients_salon_phone_unique');
            $table->unique('email', 'clients_email_unique');
            $table->unique('phone', 'clients_phone_unique');
            $table->dropIndex('clients_salon_id_index');
            $table->dropColumn('salon_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_salon_id_index');
            $table->dropColumn('salon_id');
        });
    }
};
