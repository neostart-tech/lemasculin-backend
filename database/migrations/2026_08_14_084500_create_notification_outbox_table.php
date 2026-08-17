<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'notification_outbox',
            function (Blueprint $table): void {
                $table->id();

                $table
                    ->foreignId('salon_id')
                    ->constrained('salons')
                    ->cascadeOnDelete();

                $table->string('event_type', 100);
                $table->string('aggregate_type', 50);
                $table->string('aggregate_id', 191);

                $table->string('recipient_type', 50);
                $table->string('recipient_id', 191);

                $table->string('channel', 30);
                $table->string('destination', 255);

                /*
                 * Snapshot métier figé au moment où l'événement est
                 * enregistré. La livraison ultérieure ne doit pas dépendre
                 * de l'état courant des modèles User, Client, Payment
                 * ou Order.
                 */
                $table->json('payload');

                $table
                    ->string('deduplication_key', 191)
                    ->unique();

                $table
                    ->string('status', 20)
                    ->default('pending');

                $table
                    ->unsignedInteger('attempts')
                    ->default(0);

                $table
                    ->timestamp('available_at')
                    ->useCurrent();

                $table
                    ->timestamp('processing_at')
                    ->nullable();

                $table
                    ->timestamp('sent_at')
                    ->nullable();

                $table
                    ->timestamp('failed_at')
                    ->nullable();

                $table
                    ->text('last_error')
                    ->nullable();

                $table->timestamps();

                $table->index(
                    ['status', 'available_at'],
                    'notification_outbox_delivery_index'
                );

                $table->index(
                    ['salon_id', 'status'],
                    'notification_outbox_salon_status_index'
                );

                $table->index(
                    [
                        'aggregate_type',
                        'aggregate_id',
                    ],
                    'notification_outbox_aggregate_index'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'notification_outbox'
        );
    }
};
