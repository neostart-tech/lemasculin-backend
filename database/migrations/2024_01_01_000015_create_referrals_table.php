<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('referree_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->string('code')->index(); // unique referral code if needed
            $table->integer('points_awarded')->default(0);
            $table->enum('status', ['pending', 'completed', 'expired'])->default('pending');
            $table->timestamp('converted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
    }
};
