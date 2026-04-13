<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->string('type'); // stock, payment, subscription, general
            $table->string('severity')->default('info'); // info, warning, critical
            $table->string('title');
            $table->text('message');
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->boolean('is_actionable')->default(false);
            $table->json('data')->nullable(); // contextual data
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};
