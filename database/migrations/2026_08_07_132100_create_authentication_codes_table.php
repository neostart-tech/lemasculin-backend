<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('authentication_codes')) {
            return;
        }

        Schema::create(
            'authentication_codes',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('salon_id')
                    ->constrained('salons')
                    ->cascadeOnDelete();

                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->string('channel', 20);
                $table->string('purpose', 30);
                $table->string('destination', 191);
                $table->string('code_hash', 255);

                $table->unsignedSmallInteger('attempts')
                    ->default(0);

                $table->unsignedSmallInteger('max_attempts')
                    ->default(5);

                $table->unsignedSmallInteger('resend_count')
                    ->default(0);

                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')
                    ->nullable();

                $table->timestamps();

                $table->index(
                    [
                        'salon_id',
                        'user_id',
                        'channel',
                        'purpose',
                        'consumed_at',
                    ],
                    'auth_codes_identity_active_index'
                );

                $table->index(
                    [
                        'salon_id',
                        'destination',
                        'channel',
                        'purpose',
                    ],
                    'auth_codes_destination_index'
                );

                $table->index(
                    'expires_at',
                    'auth_codes_expires_index'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'authentication_codes'
        );
    }
};
