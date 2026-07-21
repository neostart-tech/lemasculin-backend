<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salons', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('domain')->nullable()->unique();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->text('address')->nullable();
            $table->string('logo')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_default')->default(false)->index();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        // Création automatique du salon correspondant aux données historiques.
        // Ainsi, l'ancien frontend reste fonctionnel immédiatement après migrate.
        DB::table('salons')->insert([
            'name' => (string) config('salons.historical.name', 'Le Masculin'),
            'slug' => (string) config('salons.historical.slug', 'le-masculin'),
            'domain' => config('salons.historical.domain'),
            'is_active' => true,
            'is_default' => true,
            'settings' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('salons');
    }
};
