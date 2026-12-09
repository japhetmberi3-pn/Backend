<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Offre attribuée automatiquement à une pharmacie dès sa certification (50 produits en vente). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('subscription_plans', 'is_default')) {
            Schema::table('subscription_plans', fn (Blueprint $t) => $t->boolean('is_default')->default(false)->after('active'));
        }
    }

    public function down(): void
    {
        Schema::table('subscription_plans', fn (Blueprint $t) => $t->dropColumn('is_default'));
    }
};
