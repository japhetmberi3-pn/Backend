<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comptabilité de l'officine (§3.7, §12, §16) : comptes de trésorerie, catégories de dépenses,
 * dépenses et réglages (exercice, clôture de période). Tout est rattaché à une pharmacie (shop_id).
 * Les recettes ne sont pas recopiées : elles sont lues dans les ventes au comptoir et les commandes remises.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('type', 20); // cash | bank | mobile | other
            // Moyen de paiement des ventes encaissé sur ce compte (cash, mtn, airtel, card) : un seul compte par moyen.
            $table->string('method_key', 20)->nullable();
            $table->bigInteger('opening_balance')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['shop_id', 'name']);
            $table->unique(['shop_id', 'method_key']);
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['shop_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_account_id')->constrained()->restrictOnDelete();
            $table->string('label', 150);
            $table->unsignedInteger('amount');
            $table->string('supplier', 120)->nullable();
            $table->string('reference', 60)->nullable(); // n° de facture ou de pièce
            $table->string('note', 255)->nullable();
            $table->string('recorded_by', 150);
            $table->string('status', 20)->default('recorded'); // recorded | cancelled
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by', 150)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'date']);
        });

        Schema::create('accounting_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(1);
            // Période clôturée : aucune dépense ne peut être saisie ou annulée à cette date ou avant.
            $table->date('locked_until')->nullable();
            // Au-delà de ce montant, le n° de facture est obligatoire (0 = jamais).
            $table->unsignedInteger('reference_required_above')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_settings');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('accounting_accounts');
    }
};
