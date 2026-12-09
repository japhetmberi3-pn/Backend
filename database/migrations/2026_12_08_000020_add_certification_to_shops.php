<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Certification PharmaConnect : obtenue automatiquement à partir de 50 produits en vente. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('shops', 'certified_at')) {
            Schema::table('shops', fn (Blueprint $t) => $t->timestamp('certified_at')->nullable()->index());
        }
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $t) => $t->dropColumn('certified_at'));
    }
};
