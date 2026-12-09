<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abonnements des pharmacies (cahier des charges §13) : offres et tarifs, abonnement de chaque
 * pharmacie (activation, suspension, échéance, renouvellement) et paiements enregistrés.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('price');                 // FCFA par période
            $table->unsignedSmallInteger('duration_months');  // 1, 3, 12…
            $table->json('features')->nullable();             // fonctionnalités incluses
            // Offre réservée aux pharmacies certifiées (50 produits en vente).
            $table->boolean('requires_certification')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id')->index();
            $table->foreignId('plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('status', 20)->default('active')->index(); // active, suspended, expired, cancelled
            $table->date('started_at');
            $table->date('ends_at')->index();
            $table->boolean('auto_renew')->default(false);
            $table->string('suspension_reason', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('amount');
            $table->string('method', 30); // especes, airtel_money, mtn_momo, virement
            $table->string('reference', 100)->nullable();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('recorded_by', 150)->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_plans');
    }
};
