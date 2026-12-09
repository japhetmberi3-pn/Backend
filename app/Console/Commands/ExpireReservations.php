<?php

namespace App\Console\Commands;

use App\Http\Controllers\Backoffice\OrderController;
use App\Models\Order;
use App\Models\Product;
use App\Support\AppContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Réservations (§11) : le stock est réservé à la commande ; une réservation non confirmée
 * après le délai d'expiration (48 h) est annulée et son stock libéré automatiquement.
 */
class ExpireReservations extends Command
{
    protected $signature = 'reservations:expire {--app=pharmaconnect : site concerné} {--hours= : délai (défaut : 48 h)}';

    protected $description = 'Annule les réservations non confirmées expirées et libère leur stock';

    public function handle(): int
    {
        AppContext::use($this->option('app'));
        $hours = (int) ($this->option('hours') ?: OrderController::reservationHours());
        $count = 0;

        Order::where('order_type', 'purchase')->where('status', 'pending')
            ->where('created_at', '<', now()->subHours($hours))
            ->orderBy('id')->chunkById(100, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    DB::transaction(function () use ($order, &$count) {
                        // Relu et verrouillé : une confirmation de dernière seconde l'emporte.
                        $fresh = Order::lockForUpdate()->find($order->id);
                        if (!$fresh || $fresh->status !== 'pending') {
                            return;
                        }
                        foreach ($fresh->items as $item) {
                            $product = Product::lockForUpdate()->find($item->product_id);
                            if ($product) {
                                Product::$movementContext = ['reason' => 'expiration', 'note' => 'Réservation ' . ($fresh->tracking_number ?? '#' . $fresh->id) . ' expirée'];
                                $product->update(['stock' => $product->stock + $item->quantity]);
                                Product::$movementContext = null;
                            }
                        }
                        $fresh->update(['status' => 'cancelled']);
                        $count++;
                    });
                }
            });

        $this->info("{$count} réservation(s) expirée(s) annulée(s), stock libéré.");

        return self::SUCCESS;
    }
}
