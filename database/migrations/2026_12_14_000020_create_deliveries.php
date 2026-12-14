<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Livraisons (§11) : livreurs (de PharmaConnect ou d'une pharmacie) et suivi de chaque
 * commande livrée : attribution, départ, remise contre un code donné au client, échec.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('couriers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id')->nullable()->index(); // null : livreur de PharmaConnect
            $t->string('name', 120);
            $t->string('phone', 30);
            $t->string('vehicle', 20)->nullable();
            $t->string('zone', 150)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->string('delivery_status', 20)->nullable()->index();
            $t->unsignedBigInteger('courier_id')->nullable()->index();
            $t->string('delivery_code', 6)->nullable();
            $t->unsignedInteger('delivery_fee')->default(0);
            $t->timestamp('assigned_at')->nullable();
            $t->timestamp('out_for_delivery_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->string('delivery_failed_reason', 255)->nullable();
            $t->unsignedTinyInteger('delivery_attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['delivery_status', 'courier_id', 'delivery_code', 'delivery_fee', 'assigned_at', 'out_for_delivery_at', 'delivered_at', 'delivery_failed_reason', 'delivery_attempts']));
        Schema::dropIfExists('couriers');
    }
};
