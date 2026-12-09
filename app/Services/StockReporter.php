<?php

namespace App\Services;

use App\Mail\StockReportMail;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\StockReport;
use App\Notifications\StockReportNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Rapport « état du stock » : 24 h après la première baisse de stock non encore signalée,
 * la pharmacie reçoit une notification dans l'application et un e-mail récapitulatif.
 * Un e-mail qui échoue (Gmail indisponible) est renvoyé au passage suivant.
 */
class StockReporter
{
    public const MAX_ATTEMPTS = 5;

    /**
     * @return array{reports: int, emailed: int, failed: int}
     */
    public function run(int $hours = 24): array
    {
        $result = ['reports' => 0, 'emailed' => 0, 'failed' => 0];

        // 1. Renvoi des e-mails restés en échec.
        foreach (StockReport::whereNull('emailed_at')->where('attempts', '<', self::MAX_ATTEMPTS)->with(['user', 'shop'])->get() as $report) {
            $this->email($report) ? $result['emailed']++ : $result['failed']++;
        }

        // 2. Pharmacies dont une baisse de stock attend depuis au moins $hours heures.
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
            $report->user->notify(new StockReportNotification($report));
            $this->email($report) ? $result['emailed']++ : $result['failed']++;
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

    private function email(StockReport $report): bool
    {
        if (!$report->user?->email) {
            $report->update(['attempts' => self::MAX_ATTEMPTS, 'last_error' => 'Aucune adresse e-mail.']);

            return false;
        }

        try {
            Mail::to($report->user->email, $report->user->name)->send(new StockReportMail($report));
            $report->update(['emailed_at' => now(), 'attempts' => $report->attempts + 1, 'last_error' => null]);

            return true;
        } catch (\Throwable $e) {
            report($e);
            $report->update(['attempts' => $report->attempts + 1, 'last_error' => Str::limit($e->getMessage(), 1000)]);

            return false;
        }
    }
}
