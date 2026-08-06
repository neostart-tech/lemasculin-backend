<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertRequiredTablesExist();
        $this->assertSalonAssignmentsAreComplete();

        Schema::table('reservations', function (Blueprint $table): void {
            $table
                ->unsignedBigInteger('salon_id')
                ->nullable(false)
                ->change();

            $table
                ->decimal('deposit_required_amount', 10, 2)
                ->default(0)
                ->after('total_price');

            $table
                ->decimal('deposit_paid_amount', 10, 2)
                ->default(0)
                ->after('deposit_required_amount');

            $table
                ->unsignedTinyInteger('reschedule_count')
                ->default(0)
                ->after('deposit_paid_amount');

            $table
                ->dateTime('last_rescheduled_at')
                ->nullable()
                ->after('reschedule_count');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table
                ->unsignedBigInteger('salon_id')
                ->nullable(false)
                ->change();

            $table
                ->string('purpose', 20)
                ->default('full')
                ->after('amount');

            $table
                ->dateTime('paid_at')
                ->nullable()
                ->after('status');

            $table->index(
                ['salon_id', 'reservation_id', 'status'],
                'payments_salon_reservation_status_index'
            );
        });

        Schema::create(
            'reservation_reschedules',
            function (Blueprint $table): void {
                $table->id();

                $table
                    ->foreignId('salon_id')
                    ->constrained('salons')
                    ->cascadeOnDelete();

                $table
                    ->foreignId('reservation_id')
                    ->constrained('reservations')
                    ->cascadeOnDelete();

                $table
                    ->foreignId('old_employee_id')
                    ->nullable()
                    ->constrained('employees')
                    ->nullOnDelete();

                $table
                    ->foreignId('new_employee_id')
                    ->nullable()
                    ->constrained('employees')
                    ->nullOnDelete();

                $table
                    ->foreignId('rescheduled_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->dateTime('old_scheduled_at');
                $table->dateTime('new_scheduled_at');
                $table->string('source', 20)->default('client');
                $table->boolean('was_free')->default(false);
                $table->text('reason')->nullable();
                $table->timestamps();

                $table->index(
                    ['salon_id', 'reservation_id'],
                    'reservation_reschedules_salon_reservation_index'
                );

                $table->index(
                    ['salon_id', 'new_scheduled_at'],
                    'reservation_reschedules_salon_date_index'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_reschedules');

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(
                'payments_salon_reservation_status_index'
            );

            $table->dropColumn([
                'purpose',
                'paid_at',
            ]);

            $table
                ->unsignedBigInteger('salon_id')
                ->nullable()
                ->change();
        });

        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropColumn([
                'deposit_required_amount',
                'deposit_paid_amount',
                'reschedule_count',
                'last_rescheduled_at',
            ]);

            $table
                ->unsignedBigInteger('salon_id')
                ->nullable()
                ->change();
        });
    }

    private function assertRequiredTablesExist(): void
    {
        foreach (
            [
                'salons',
                'users',
                'employees',
                'reservations',
                'payments',
            ] as $table
        ) {
            if (!Schema::hasTable($table)) {
                throw new \LogicException(
                    "Required table [{$table}] is missing."
                );
            }
        }
    }

    private function assertSalonAssignmentsAreComplete(): void
    {
        foreach (['reservations', 'payments'] as $table) {
            if (
                DB::table($table)
                    ->whereNull('salon_id')
                    ->exists()
            ) {
                throw new \LogicException(
                    "Table [{$table}] contains rows without salon_id."
                );
            }
        }
    }
};
