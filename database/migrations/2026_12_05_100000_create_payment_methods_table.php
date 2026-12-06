<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
        |--------------------------------------------------------------------------
        | MODES DE PAIEMENT (activables depuis l'admin)
        |--------------------------------------------------------------------------
        */
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('description')->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        DB::table('payment_methods')->insert([
            'code' => 'cash_on_delivery',
            'name' => 'Paiement à la livraison',
            'description' => 'Le client paie en espèces à la réception de sa commande.',
            'enabled' => true,
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /*
        |--------------------------------------------------------------------------
        | PAIEMENT SUR LES COMMANDES
        |--------------------------------------------------------------------------
        |
        | Les commandes existantes sont rattachées au paiement à la livraison,
        | statut "pending" (à encaisser).
        |
        */
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_method')
                ->default('cash_on_delivery')
                ->after('order_type');

            $table->string('payment_status')
                ->default('pending')
                ->after('payment_method');

            $table->timestamp('paid_at')
                ->nullable()
                ->after('payment_status');

            $table->index('payment_method');
            $table->index('payment_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_method']);
            $table->dropIndex(['payment_status']);
            $table->dropColumn(['payment_method', 'payment_status', 'paid_at']);
        });

        Schema::dropIfExists('payment_methods');
    }
};
