<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Compteur annuel des numéros de commande (CO-AAAA-NNNN), incrémenté sous verrou. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_counters', function (Blueprint $t) {
            $t->unsignedSmallInteger('year')->primary();
            $t->unsignedInteger('last')->default(0);
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->index(['order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropIndex(['order_id', 'status']));
        Schema::dropIfExists('order_counters');
    }
};
