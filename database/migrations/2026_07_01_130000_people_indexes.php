<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Migration additive (module « people ») : un seul palier par nombre de parrainés, index de lecture. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referral_tiers', fn (Blueprint $t) => $t->unique('referrals_required'));
        Schema::table('visits', fn (Blueprint $t) => $t->index('subscription_id'));
        Schema::table('invoices', fn (Blueprint $t) => $t->index('client_id'));
    }

    public function down(): void
    {
        Schema::table('referral_tiers', fn (Blueprint $t) => $t->dropUnique(['referrals_required']));
        Schema::table('visits', fn (Blueprint $t) => $t->dropIndex(['subscription_id']));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropIndex(['client_id']));
    }
};
