<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\StockReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Gestion des stocks vue par PharmaConnect : état du stock de chaque pharmacie (ruptures,
 * stocks faibles, lots proches de la péremption ou périmés) et liste des alertes.
 * Consultation : les entrées / sorties se font dans l'espace de chaque officine.
 */
class StockOverviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'shop_id' => ['nullable', 'integer'],
            'alert' => ['nullable', Rule::in(['out', 'low', 'expiring', 'expired'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $low = StockReport::lowStock();
        $today = now()->toDateString();
        $soon = now()->addDays(ProductBatch::alertDays())->toDateString();
        $shopId = $v['shop_id'] ?? null;

        $products = Product::whereNull('archived_at')->whereNotNull('shop_id');
        $batches = ProductBatch::inStock()->whereNotNull('shop_id');

        // Par pharmacie.
        $perShop = (clone $products)->selectRaw('shop_id, COUNT(*) as products, SUM(stock <= 0) as out_count, SUM(stock > 0 AND stock <= ?) as low_count, SUM(stock) as units', [$low])->groupBy('shop_id')->get()->keyBy('shop_id');
        $expiring = (clone $batches)->whereBetween('expiry_date', [$today, $soon])->selectRaw('shop_id, COUNT(*) as n')->groupBy('shop_id')->pluck('n', 'shop_id');
        $expired = (clone $batches)->where('expiry_date', '<', $today)->selectRaw('shop_id, COUNT(*) as n')->groupBy('shop_id')->pluck('n', 'shop_id');
        $lastMove = StockMovement::whereNotNull('shop_id')->selectRaw('shop_id, MAX(created_at) as at')->groupBy('shop_id')->pluck('at', 'shop_id');
        $pharmacies = Shop::orderBy('name')->get(['id', 'name', 'account_status'])->map(fn ($s) => [
            'id' => $s->id, 'name' => $s->name, 'suspended' => $s->account_status !== 'active',
            'products' => (int) ($perShop[$s->id]->products ?? 0), 'units' => (int) ($perShop[$s->id]->units ?? 0),
            'out' => (int) ($perShop[$s->id]->out_count ?? 0), 'low' => (int) ($perShop[$s->id]->low_count ?? 0),
            'expiring' => (int) ($expiring[$s->id] ?? 0), 'expired' => (int) ($expired[$s->id] ?? 0),
            'last_movement_at' => $lastMove[$s->id] ?? null,
        ]);
        $names = $pharmacies->pluck('name', 'id');

        // Alertes détaillées.
        $alert = $v['alert'] ?? null;
        $search = isset($v['search']) ? '%' . addcslashes($v['search'], '%_\\') . '%' : null;
        $productAlerts = in_array($alert, [null, 'out', 'low'], true)
            ? (clone $products)->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
                ->when($search, fn ($q) => $q->where('name', 'like', $search))
                ->when($alert === 'out', fn ($q) => $q->where('stock', '<=', 0), fn ($q) => $q->when($alert === 'low', fn ($w) => $w->whereBetween('stock', [1, $low]), fn ($w) => $w->where('stock', '<=', $low)))
                ->orderBy('stock')->orderBy('name')->limit(200)->get(['id', 'name', 'stock', 'shop_id', 'dosage', 'form'])
                ->map(fn ($p) => ['kind' => $p->stock <= 0 ? 'out' : 'low', 'product' => ['id' => $p->id, 'name' => trim("{$p->name} {$p->dosage}")], 'stock' => (int) $p->stock, 'pharmacy' => ['id' => $p->shop_id, 'name' => $names[$p->shop_id] ?? "#{$p->shop_id}"]])
            : collect();
        $batchAlerts = in_array($alert, [null, 'expiring', 'expired'], true)
            ? (clone $batches)->with('product:id,name,dosage')->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
                ->when($search, fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', $search)))
                ->when($alert === 'expired', fn ($q) => $q->where('expiry_date', '<', $today), fn ($q) => $q->when($alert === 'expiring', fn ($w) => $w->whereBetween('expiry_date', [$today, $soon]), fn ($w) => $w->where('expiry_date', '<=', $soon)))
                ->orderBy('expiry_date')->limit(200)->get()
                ->map(fn ($b) => ['batch_id' => $b->id, 'kind' => $b->expiry_date->toDateString() < $today ? 'expired' : 'expiring', 'product' => ['id' => $b->product_id, 'name' => trim(($b->product?->name ?? '') . ' ' . ($b->product?->dosage ?? ''))], 'lot' => $b->lot_number, 'remaining' => (int) $b->remaining, 'expiry_date' => $b->expiry_date->toDateString(), 'days_left' => (int) now()->startOfDay()->diffInDays($b->expiry_date, false), 'pharmacy' => ['id' => $b->shop_id, 'name' => $names[$b->shop_id] ?? "#{$b->shop_id}"]])
            : collect();

        return response()->json([
            'can_manage' => $request->user()->hasPermission('stock.manage'),
            'thresholds' => ['low_stock' => $low, 'expiry_days' => ProductBatch::alertDays()],
            'totals' => [
                'pharmacies' => $pharmacies->count(),
                'products' => $pharmacies->sum('products'),
                'out' => $pharmacies->sum('out'), 'low' => $pharmacies->sum('low'),
                'expiring' => $pharmacies->sum('expiring'), 'expired' => $pharmacies->sum('expired'),
            ],
            'pharmacies' => $pharmacies->values(),
            'alerts' => $productAlerts->concat($batchAlerts)->values(),
        ]);
    }
}
