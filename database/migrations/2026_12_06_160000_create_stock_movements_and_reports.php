<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suivi du stock :
 * - stock_movements : chaque changement de stock d'un produit (commande, ajustement…) ;
 * - stock_reports   : rapport « état du stock » envoyé à la pharmacie 24 h après une baisse
 *                     (notification dans l'application + e-mail, renvoyé si l'envoi échoue).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('shop_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->integer('old_stock');
            $table->integer('new_stock');
            $table->integer('change');
            $table->string('reason', 30);
            $table->timestamp('reported_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['shop_id', 'reported_at', 'created_at']);
        });

        Schema::create('stock_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id')->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->json('lines');
            $table->json('watch');
            $table->timestamp('emailed_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reports');
        Schema::dropIfExists('stock_movements');
    }
};
