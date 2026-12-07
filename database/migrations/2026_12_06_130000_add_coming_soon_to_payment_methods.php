<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modes de paiement « À venir » : affichés au client mais pas encore sélectionnables
 * (intégration non terminée), et impossibles à activer par l'admin.
 *
 * Pour PharmaConnect seulement (migrate --database=pharma) : ajoute MTN MoMo / Airtel Money
 * en « À venir » et le texte client du paiement à la livraison. ShopX n'est pas modifié.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->boolean('coming_soon')->default(false)->after('enabled');
        });

        if (Schema::getConnection()->getName() !== 'pharma') {
            return;
        }

        $db = DB::connection('pharma')->table('payment_methods');

        $db->clone()->where('code', 'cash_on_delivery')->update([
            'description' => 'Payez lorsque votre commande vous est remise.',
            'updated_at' => now(),
        ]);

        if (!$db->clone()->where('code', 'mobile_money')->exists()) {
            $db->clone()->insert([
                'code' => 'mobile_money',
                'name' => 'MTN MoMo / Airtel Money',
                'description' => 'Paiement mobile intégré prochainement.',
                'enabled' => false,
                'coming_soon' => true,
                'position' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getName() === 'pharma') {
            DB::connection('pharma')->table('payment_methods')->where('code', 'mobile_money')->delete();
        }

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn('coming_soon');
        });
    }
};
