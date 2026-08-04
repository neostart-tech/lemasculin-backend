<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_working_hours', function (Blueprint $table) {
            $table->id();

            $table->foreignId('salon_id')
                ->constrained('salons')
                ->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');

            /*
             * Numérotation ISO-8601 :
             * 1 = lundi
             * 2 = mardi
             * 3 = mercredi
             * 4 = jeudi
             * 5 = vendredi
             * 6 = samedi
             * 7 = dimanche
             */
            $table->unsignedTinyInteger('day_of_week');

            /*
             * Plusieurs plages peuvent être définies le même jour.
             * Exemple : 08:00-12:00 puis 14:00-18:00.
             */
            $table->time('start_time');
            $table->time('end_time');

            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->unique(
                [
                    'employee_id',
                    'day_of_week',
                    'start_time',
                    'end_time',
                ],
                'employee_working_hours_period_unique'
            );

            $table->index(
                [
                    'salon_id',
                    'day_of_week',
                    'is_active',
                ],
                'employee_working_hours_availability_index'
            );

            $table->foreign(
                ['employee_id', 'salon_id'],
                'employee_working_hours_employee_salon_foreign'
            )
                ->references(['id', 'salon_id'])
                ->on('employees')
                ->cascadeOnDelete();
        });

        DB::statement(
            'ALTER TABLE `employee_working_hours`
             ADD CONSTRAINT `employee_working_hours_day_check`
             CHECK (`day_of_week` BETWEEN 1 AND 7)'
        );

        DB::statement(
            'ALTER TABLE `employee_working_hours`
             ADD CONSTRAINT `employee_working_hours_time_check`
             CHECK (`start_time` < `end_time`)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_working_hours');
    }
};
