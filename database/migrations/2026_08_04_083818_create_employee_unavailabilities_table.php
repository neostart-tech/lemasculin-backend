<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_unavailabilities', function (Blueprint $table) {
            $table->id();

            $table->foreignId('salon_id')
                ->constrained('salons')
                ->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');

            $table->dateTime('starts_at');
            $table->dateTime('ends_at');

            /*
             * Valeurs attendues :
             * absence, conge, pause, maladie, formation, indisponibilite.
             */
            $table->string('type', 50)->default('indisponibilite');

            $table->string('reason')->nullable();
            $table->text('notes')->nullable();

            /*
             * L'appartenance de l'auteur au salon sera contrôlée
             * dans le service métier avant l'enregistrement.
             */
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->index(
                [
                    'salon_id',
                    'employee_id',
                    'starts_at',
                    'ends_at',
                ],
                'employee_unavailabilities_period_index'
            );

            $table->foreign(
                ['employee_id', 'salon_id'],
                'employee_unavailabilities_employee_salon_foreign'
            )
                ->references(['id', 'salon_id'])
                ->on('employees')
                ->cascadeOnDelete();

        });

        DB::statement(
            'ALTER TABLE `employee_unavailabilities`
             ADD CONSTRAINT `employee_unavailabilities_time_check`
             CHECK (`starts_at` < `ends_at`)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_unavailabilities');
    }
};
