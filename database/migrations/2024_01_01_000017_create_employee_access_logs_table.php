<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_access_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('action'); // login, logout, create_sale, update_stock, etc.
            $table->string('target_type')->nullable(); // e.g., 'Reservation', 'StockItem'
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->json('payload')->nullable(); // changed data
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_access_logs');
    }
};
