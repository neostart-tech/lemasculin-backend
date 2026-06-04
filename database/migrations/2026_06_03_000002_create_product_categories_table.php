<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->timestamps();
        });
        
        // Seed default categories
        DB::table('product_categories')->insert([
            ['name' => 'Shampooings', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Gels', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Huiles', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Soins Visage', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Accessoires', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Parfums', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Entretien Barbe', 'created_at' => now(), 'updated_at' => now()]
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('product_categories');
    }
};
