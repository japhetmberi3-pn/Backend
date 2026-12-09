<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abonnement en libre-service : le pharmacien certifié paie par Mobile Money et déclare la
 * référence de sa transaction (activation immédiate) ; MUZAYA vérifie après coup.
 * Rappels automatiques avant échéance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->boolean('declared')->default(false)->after('recorded_by'); // saisi par la pharmacie
            $table->string('payer_phone', 30)->nullable()->after('declared');
            $table->timestamp('verified_at')->nullable()->after('payer_phone');
            $table->string('verified_by', 150)->nullable()->after('verified_at');
            $table->timestamp('rejected_at')->nullable()->after('verified_by');
            $table->string('rejection_reason', 255)->nullable()->after('rejected_at');
            // Une même transaction Mobile Money ne peut servir qu'une fois.
            $table->unique(['method', 'reference']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedSmallInteger('last_reminder_days')->nullable()->after('suspension_reason');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->dropUnique(['method', 'reference']);
            $table->dropColumn(['declared', 'payer_phone', 'verified_at', 'verified_by', 'rejected_at', 'rejection_reason']);
        });
        Schema::table('subscriptions', fn (Blueprint $t) => $t->dropColumn('last_reminder_days'));
    }
};
