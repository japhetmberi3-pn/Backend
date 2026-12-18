<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Santé des pharmacies partenaires : activité sur PharmaConnect, calculée chaque jour. */
return new class extends Migration
{
    protected $connection = 'backoffice';

    public function up(): void
    {
        Schema::table('crm_accounts', function (Blueprint $t) {
            $t->string('health', 12)->nullable()->index()->after('stage')->comment('actif, en_baisse ou inactif (partenaires seulement)');
            $t->timestamp('activity_at')->nullable()->comment('dernière activité sur la plateforme');
            $t->unsignedInteger('orders_30d')->nullable();
            $t->unsignedInteger('orders_prev_30d')->nullable();
            $t->timestamp('health_checked_at')->nullable();
            $t->timestamp('health_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crm_accounts', function (Blueprint $t) {
            $t->dropIndex(['health']);
            $t->dropColumn(['health', 'activity_at', 'orders_30d', 'orders_prev_30d', 'health_checked_at', 'health_alerted_at']);
        });
    }
};
