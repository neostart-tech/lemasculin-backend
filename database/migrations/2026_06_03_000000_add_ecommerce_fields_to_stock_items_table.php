<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_items', function (Blueprint $table) {
            if (!Schema::hasColumn('stock_items', 'category')) {
                $table->string('category')->nullable()->after('name');
            }
            if (!Schema::hasColumn('stock_items', 'brand')) {
                $table->string('brand')->nullable()->after('category');
            }
            if (!Schema::hasColumn('stock_items', 'image')) {
                $table->string('image')->nullable()->after('is_active');
            }
            if (!Schema::hasColumn('stock_items', 'status')) {
                $table->enum('status', ['actif', 'brouillon', 'rupture'])->default('actif')->after('is_active');
            }
        });
    }

    public function down(): void
    {
        Schema::table('stock_items', function (Blueprint $table) {
            $table->dropColumn(['category', 'brand', 'image', 'status']);
        });
    }
};
