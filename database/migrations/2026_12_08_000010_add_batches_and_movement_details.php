<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gestion des stocks d'officine (§8) : lots avec date de péremption, et mouvements
 * détaillés (type, auteur du back-office, commentaire, lot concerné).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_batches')) {
            Schema::create('product_batches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id')->index();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->string('lot_number', 60);
                $table->date('expiry_date')->index();
                $table->unsignedInteger('quantity');   // reçue
                $table->unsignedInteger('remaining');  // encore en rayon
                $table->string('supplier', 150)->nullable();
                $table->string('received_by', 150)->nullable();
                $table->timestamp('withdrawn_at')->nullable(); // lot retiré (périmé, rappel…)
                $table->timestamps();
                $table->index(['shop_id', 'expiry_date']);
            });
        }

        Schema::table('stock_movements', function (Blueprint $table) {
            if (!Schema::hasColumn('stock_movements', 'actor_name')) {
                $table->string('actor_name', 150)->nullable()->after('user_id');
                $table->string('note', 255)->nullable()->after('reason');
                $table->unsignedBigInteger('batch_id')->nullable()->after('note');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_batches');
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn(['actor_name', 'note', 'batch_id']));
    }
};
