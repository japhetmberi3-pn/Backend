<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transporteurs : livreur indépendant ou société de livraison, avec ses papiers,
 * son tarif par course, et la remise à la pharmacie de l'argent encaissé chez le client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('couriers', function (Blueprint $t) {
            $t->string('kind', 12)->default('person')->after('shop_id'); // person | company
            $t->string('contact_name', 120)->nullable()->after('name');
            $t->string('plate_number', 30)->nullable()->after('vehicle');
            $t->string('id_number', 60)->nullable()->after('plate_number');
            $t->unsignedInteger('fee_per_delivery')->nullable()->after('zone');
            $t->text('notes')->nullable()->after('fee_per_delivery');
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->timestamp('cash_remitted_at')->nullable()->after('delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('cash_remitted_at'));
        Schema::table('couriers', fn (Blueprint $t) => $t->dropColumn(['kind', 'contact_name', 'plate_number', 'id_number', 'fee_per_delivery', 'notes']));
    }
};
