<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_service', function (Blueprint $table) {
            $table->id();

            $table->foreignId('salon_id')
                ->constrained('salons')
                ->cascadeOnDelete();

            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('service_id');

            $table->timestamps();

            /*
             * Un employé ne peut être associé qu'une seule fois
             * à un service dans un salon donné.
             */
            $table->unique(
                ['salon_id', 'employee_id', 'service_id'],
                'employee_service_salon_employee_service_unique'
            );

            $table->index(
                ['salon_id', 'service_id'],
                'employee_service_salon_service_index'
            );

            /*
             * Les contraintes composites garantissent que l'employé
             * et le service appartiennent au salon indiqué par la ligne.
             */
            $table->foreign(
                ['employee_id', 'salon_id'],
                'employee_service_employee_salon_foreign'
            )
                ->references(['id', 'salon_id'])
                ->on('employees')
                ->cascadeOnDelete();

            $table->foreign(
                ['service_id', 'salon_id'],
                'employee_service_service_salon_foreign'
            )
                ->references(['id', 'salon_id'])
                ->on('services')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_service');
    }
};
