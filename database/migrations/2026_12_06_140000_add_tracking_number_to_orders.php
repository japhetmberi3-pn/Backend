<?php

use App\Models\Order;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Numéro de suivi des commandes (ex. PC-2612-K7M4XQ), imprimé sur le reçu.
 * Généré automatiquement à la création (Order::booted) ; les commandes existantes
 * en reçoivent un ici. Vaut pour ShopX (préfixe SX) et PharmaConnect (préfixe PC).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('tracking_number', 20)->nullable()->unique()->after('id');
        });

        $connection = Schema::getConnection()->getName();
        $orders = DB::connection($connection)->table('orders');

        $orders->clone()->whereNull('tracking_number')->orderBy('id')->select(['id', 'created_at'])
            ->chunkById(200, function ($rows) use ($orders, $connection) {
                foreach ($rows as $row) {
                    $orders->clone()->where('id', $row->id)->update([
                        'tracking_number' => Order::newTrackingNumber($connection, $row->created_at),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['tracking_number']);
            $table->dropColumn('tracking_number');
        });
    }
};
