<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fournisseurs et approvisionnements (§9) : fournisseurs, bons de commande, réceptions (livraisons,
 * avec lot et péremption), factures fournisseurs et leurs règlements (reliés à la comptabilité).
 * Tout est rattaché à UNE pharmacie (shop_id) : les achats de deux officines ne se mélangent jamais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('contact_name', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address', 255)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable(); // délai de paiement habituel
            $table->string('notes', 500)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['shop_id', 'name']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('reference', 30);
            $table->string('status', 20)->default('draft'); // draft | ordered | partial | received | cancelled
            $table->date('expected_at')->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->unsignedBigInteger('total')->default(0); // FCFA
            $table->string('notes', 500)->nullable();
            $table->string('created_by', 150);
            $table->timestamps();
            $table->unique(['shop_id', 'reference']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('received_quantity')->default(0);
            $table->unsignedInteger('unit_cost'); // prix d'achat unitaire, FCFA
            $table->timestamps();
        });

        Schema::create('purchase_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('shop_id')->index();
            $table->date('delivered_at');
            $table->string('delivery_note', 60)->nullable(); // n° de bon de livraison
            $table->string('note', 255)->nullable();
            $table->string('received_by', 150);
            $table->timestamps();
        });

        Schema::create('purchase_delivery_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('lot_number', 60);
            $table->date('expiry_date');
            $table->unsignedBigInteger('batch_id')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 60);
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->string('status', 20)->default('unpaid'); // unpaid | partial | paid | cancelled
            $table->string('note', 255)->nullable();
            $table->string('recorded_by', 150);
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'supplier_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('supplier_invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedBigInteger('amount');
            $table->foreignId('accounting_account_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('expense_id')->nullable(); // dépense créée en comptabilité
            $table->string('recorded_by', 150);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_payments');
        Schema::dropIfExists('supplier_invoices');
        Schema::dropIfExists('purchase_delivery_items');
        Schema::dropIfExists('purchase_deliveries');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('suppliers');
    }
};
