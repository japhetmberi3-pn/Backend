<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\StockReport;
use App\Notifications\StockReportNotification;
use Illuminate\Support\Facades\DB;

/**
 * Rapport « état du stock » : 24 h après la première baisse de stock non encore signalée,
 * la pharmacie reçoit une notification (cloche de l'application + alerte sur ses appareils).
 * Plus d'e-mail : tout passe par les notifications.
 */
class StockReporter
{
    /**
     * @return array{reports: int}
     */
    public function run(int $hours = 24): array
    {
        $result = ['reports' => 0];

        // Pharmacies dont une baisse de stock attend depuis au moins $hours heures.
        $shopIds = StockMovement::whereNull('reported_at')
            ->where('change', '<', 0)
            ->whereNotNull('shop_id')
            ->groupBy('shop_id')
            ->havingRaw('MIN(created_at) <= ?', [now()->subHours($hours)])
            ->pluck('shop_id');

        foreach ($shopIds as $shopId) {
            $report = $this->buildReport($shopId);

            if (!$report) {
                continue;
            }

            $result['reports']++;
            $notification = new StockReportNotification($report);
            $report->user->notify($notification);
            \App\Services\StaffNotifier::toPharmacy((int) $shopId, 'officine.stock.view', 'stock', 'État du stock', $notification->toArray($report->user)['message'], "/admin/officine/{$shopId}/stock");
        }

        return $result;
    }

    /**
     * Crée le rapport d'une pharmacie et marque ses mouvements comme signalés.
     */
    public function buildReport(int $shopId): ?StockReport
    {
        $shop = Shop::with('user')->find($shopId);

        return DB::transaction(function () use ($shop, $shopId) {
            $movements = StockMovement::whereNull('reported_at')
                ->where('shop_id', $shopId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($movements->isEmpty()) {
                return null;
            }

            StockMovement::whereIn('id', $movements->pluck('id'))->update(['reported_at' => now()]);

            // Pharmacie (ou son compte) supprimée : mouvements clos sans rapport.
            if (!$shop?->user) {
                return null;
            }

            $products = Product::whereIn('id', $movements->pluck('product_id')->unique())->get()->keyBy('id');

            $lines = $movements->groupBy('product_id')
                ->filter(fn ($list) => $list->contains(fn ($m) => $m->change < 0))
                ->map(function ($list, $productId) use ($products) {
                    $current = (int) ($products[$productId]->stock ?? $list->last()->new_stock);

                    return [
                        'product_id' => (int) $productId,
                        'name' => $products[$productId]->name ?? 'Produit supprimé',
                        'start' => (int) $list->first()->old_stock,
                        'out' => (int) -$list->where('change', '<', 0)->sum('change'),
                        'in' => (int) $list->where('change', '>', 0)->sum('change'),
                        'current' => $current,
                        'state' => StockReport::state($current),
                    ];
                })
                ->sortBy([['current', 'asc'], ['name', 'asc']])
                ->values()
                ->all();

            if ($lines === []) {
                return null;
            }

            $watch = Product::where('shop_id', $shopId)
                ->where('stock', '<=', StockReport::lowStock())
                ->orderBy('stock')
                ->orderBy('name')
                ->limit(100)
                ->get(['id', 'name', 'stock'])
                ->map(fn ($p) => ['product_id' => $p->id, 'name' => $p->name, 'current' => (int) $p->stock, 'state' => StockReport::state((int) $p->stock)])
                ->all();

            return StockReport::create([
                'shop_id' => $shopId,
                'user_id' => $shop->user->id,
                'period_start' => $movements->first()->created_at,
                'period_end' => now(),
                'lines' => $lines,
                'watch' => $watch,
            ])->setRelation('user', $shop->user)->setRelation('shop', $shop);
        });
    }
}
