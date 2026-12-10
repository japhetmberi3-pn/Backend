<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Http\Controllers\Backoffice\Concerns\ShopDetails;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Models\StockReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Espace d'une officine : fiche, tableau de bord de la pharmacie (§6) et activité des employés.
 */
class WorkspaceController extends OfficineController
{
    use ShopDetails;

    public function show(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $user = $request->user();

        return response()->json([
            'pharmacy' => $this->shopRow($shop),
            'role' => $user->membership($shop->id)?->role?->only(['slug', 'name']) ?? ($user->isPlatform() ? ['slug' => 'muzaya', 'name' => 'Équipe MUZAYA'] : null),
            'permissions' => $user->pharmacyPermissions($shop->id),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $products = Product::where('shop_id', $shopId)->whereNull('archived_at');
        $lineTotal = 'order_items.price * order_items.quantity';
        $sales = fn () => DB::table('order_items')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('products.shop_id', $shopId)->where('orders.status', 'delivered');
        $finance = $this->can($request, 'officine.finance.view');
        $stock = $this->can($request, 'officine.stock.view');
        $orders = $this->ordersOf($shopId);

        $since = now()->subDays(13)->startOfDay();
        $daily = $finance ? $sales()->where('orders.updated_at', '>=', $since)
            ->selectRaw('DATE(orders.updated_at) as day')->selectRaw("SUM({$lineTotal}) as total")
            ->groupBy('day')->pluck('total', 'day') : collect();
        // Ventes au comptoir (caisse) : comptées dans les recettes journalières.
        $counter = fn () => \App\Models\CounterSale::where('shop_id', $shopId)->where('status', 'completed');
        $counterDaily = $finance ? $counter()->where('created_at', '>=', $since)->selectRaw('DATE(created_at) as day, SUM(total) as total')->groupBy('day')->pluck('total', 'day') : collect();

        return response()->json([
            'kpis' => [
                'products' => (clone $products)->count(),
                'available' => (clone $products)->where('stock', '>', 0)->count(),
                'out_of_stock' => (clone $products)->where('stock', '<=', 0)->count(),
                'low_stock' => (clone $products)->whereBetween('stock', [1, StockReport::lowStock()])->count(),
                'expiring' => $stock ? ProductBatch::where('shop_id', $shopId)->inStock()->whereBetween('expiry_date', [now()->toDateString(), now()->addDays(ProductBatch::alertDays())->toDateString()])->count() : null,
                'expired' => $stock ? ProductBatch::where('shop_id', $shopId)->inStock()->where('expiry_date', '<', now()->toDateString())->count() : null,
                'orders' => (clone $orders)->count(),
                'orders_pending' => (clone $orders)->where('status', 'pending')->count(),
                'sales' => (clone $orders)->where('status', 'delivered')->count(),
                'revenue' => $finance ? (float) $sales()->sum(DB::raw($lineTotal)) : null,
                'revenue_today' => $finance ? (float) $sales()->whereDate('orders.updated_at', now()->toDateString())->sum(DB::raw($lineTotal)) + (int) $counter()->whereDate('created_at', today())->sum('total') : null,
                'counter_sales_today' => $finance ? $counter()->whereDate('created_at', today())->count() : null,
                'counter_total_today' => $finance ? (int) $counter()->whereDate('created_at', today())->sum('total') : null,
                'cash_open' => \App\Models\CashSession::where('shop_id', $shopId)->whereNull('closed_at')->exists(),
            ],
            'certification' => [
                'certified_at' => \App\Models\Shop::whereKey($shopId)->value('certified_at'),
                'products_on_sale' => \App\Services\PharmacyCertification::productCount($shopId),
                'threshold' => \App\Services\PharmacyCertification::threshold(),
            ],
            'daily_receipts' => $finance ? collect(range(13, 0))->map(function ($i) use ($daily, $counterDaily) {
                $day = now()->subDays($i)->toDateString();

                return ['day' => $day, 'label' => now()->subDays($i)->locale('fr')->isoFormat('D MMM'), 'total' => (float) ($daily[$day] ?? 0) + (float) ($counterDaily[$day] ?? 0)];
            })->values() : null,
            'movements' => $stock ? StockMovement::with('product:id,name')->where('shop_id', $shopId)->latest('id')->limit(8)->get()
                ->map(fn ($m) => ['id' => $m->id, 'product' => $m->product?->name, 'change' => $m->change, 'new_stock' => $m->new_stock, 'reason' => $m->reason, 'actor' => $m->actor_name, 'at' => $m->created_at]) : null,
            'staff_activity' => StaffAuditLog::where('shop_id', $shopId)->latest('id')->limit(8)->get(['actor_name', 'actor_role', 'action', 'target_label', 'reason', 'created_at']),
        ]);
    }

    /** Journal de l'officine : actions de ses employés (et de MUZAYA) dans son espace. */
    public function activity(Request $request): JsonResponse
    {
        $v = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100']]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        return response()->json(StaffAuditLog::where('shop_id', $this->shopId($request))
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('actor_name', 'like', $like)->orWhere('action', 'like', $like)->orWhere('target_label', 'like', $like)->orWhere('reason', 'like', $like)))
            ->latest('id')->paginate($v['per_page'] ?? 30));
    }

    /** Abonnement de l'officine (consultation) : attribué à la certification, géré par MUZAYA. */
    public function subscription(Request $request): JsonResponse
    {
        return response()->json(\App\Services\SelfServiceSubscription::overview($this->shop($request)));
    }
}
