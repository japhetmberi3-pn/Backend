<?php

namespace App\Services;

use App\Models\ProductBatch;

/**
 * Décompte des lots d'un produit : le lot qui périme en premier sort en premier (FEFO).
 * À appeler dans une transaction (les lots sont verrouillés).
 */
class BatchStock
{
    /** @return array<int, array{id:int, qty:int}> lots décomptés */
    public static function consume(int $shopId, int $productId, int $units): array
    {
        $taken = [];
        $lots = ProductBatch::where('shop_id', $shopId)->where('product_id', $productId)->inStock()
            ->orderBy('expiry_date')->lockForUpdate()->get();
        foreach ($lots as $b) {
            if ($units <= 0) {
                break;
            }
            $take = min($units, $b->remaining);
            $b->decrement('remaining', $take);
            $taken[] = ['id' => $b->id, 'qty' => $take];
            $units -= $take;
        }

        return $taken;
    }

    /** Remet des unités dans leurs lots d'origine (lots retirés depuis : ignorés). */
    public static function restore(int $shopId, array $taken): void
    {
        foreach ($taken as $t) {
            $b = ProductBatch::where('shop_id', $shopId)->whereNull('withdrawn_at')->lockForUpdate()->find($t['id'] ?? 0);
            if ($b) {
                $b->update(['remaining' => min($b->quantity, $b->remaining + (int) $t['qty'])]);
            }
        }
    }
}
