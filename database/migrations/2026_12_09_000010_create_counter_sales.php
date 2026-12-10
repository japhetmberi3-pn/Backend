<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caisse et vente au comptoir (cahier des charges §10) : sessions de caisse, ventes, lignes, mouvements de caisse.
 * Chaque ligne est rattachée à une pharmacie (shop_id) : les caisses de deux officines ne se mélangent jamais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // = shop_id tant que la caisse est ouverte, NULL une fois fermée : une seule caisse ouverte par pharmacie (index unique).
            $table->unsignedBigInteger('open_key')->nullable()->unique();
            $table->unsignedInteger('opening_float')->default(0);
            $table->string('opened_by', 150);
            $table->string('opened_via', 20); // site | backoffice
            $table->timestamp('opened_at');
            $table->string('opening_note', 255)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_by', 150)->nullable();
            $table->unsignedInteger('expected_cash')->nullable();
            $table->unsignedInteger('counted_cash')->nullable();
            $table->integer('difference')->nullable();
            $table->string('closing_note', 255)->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'opened_at']);
        });

        Schema::create('counter_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_session_id')->constrained()->restrictOnDelete();
            $table->string('number', 20);
            $table->unsignedInteger('total');
            $table->unsignedInteger('items_count');
            $table->string('payment_method', 20);
            $table->unsignedInteger('amount_received')->nullable();
            $table->unsignedInteger('change_given')->default(0);
            $table->string('payment_reference', 60)->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->boolean('prescription_checked')->default(false);
            $table->string('prescription_ref', 80)->nullable();
            $table->string('seller_name', 150);
            $table->string('seller_via', 20);
            $table->string('status', 20)->default('completed'); // completed | cancelled
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by', 150)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'created_at']);
        });

        Schema::create('counter_sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('counter_sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 255);
            $table->unsignedInteger('unit_price');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('line_total');
            // Lots décomptés (premier périmé, premier sorti) : [{"id":…,"qty":…}], pour les remettre en cas d'annulation.
            $table->json('batches')->nullable();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_session_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10); // in | out
            $table->unsignedInteger('amount');
            $table->string('reason', 255);
            $table->string('actor_name', 150);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('counter_sale_items');
        Schema::dropIfExists('counter_sales');
        Schema::dropIfExists('cash_sessions');
    }
};
