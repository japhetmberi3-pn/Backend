<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Backoffice\Concerns\ShopDetails;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Gestion des pharmacies (§5) : liste, dossier, validation des inscriptions,
 * suspension / réactivation, modification des informations administratives.
 */
class PharmacyController extends Controller
{
    use ShopDetails;

    public const VERIFICATION = ['pending', 'verified', 'rejected', 'documents_requested'];

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'verification' => ['nullable', Rule::in(self::VERIFICATION)],
            'account' => ['nullable', Rule::in(['active', 'suspended'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        $page = Shop::with('user')->withCount('products')
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('description', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))))
            ->when($v['verification'] ?? null, fn ($q, $s) => $q->where('verification_status', $s))
            ->when($v['account'] ?? null, fn ($q, $s) => $q->where('account_status', $s))
            ->latest()
            ->paginate($v['per_page'] ?? 20);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($s) => $this->shopRow($s)),
            'counts' => Shop::selectRaw('verification_status, COUNT(*) as n')->groupBy('verification_status')->pluck('n', 'verification_status'),
        ]);
    }

    /** Dossier complet d'une pharmacie (§5.2). */
    public function show(Shop $shop): JsonResponse
    {
        $shop->load('user')->loadCount('products');

        $orderIds = Order::whereHas('items.product', fn ($p) => $p->where('shop_id', $shop->id))->pluck('id');
        $orders = Order::with('user:id,name,email')->whereIn('id', $orderIds)->latest()->limit(20)->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'tracking_number' => $o->tracking_number,
                'client' => $o->user?->name,
                'order_type' => $o->order_type,
                'status' => $o->status,
                'payment_status' => $o->payment_status,
                'total' => (float) $o->items()->whereHas('product', fn ($p) => $p->where('shop_id', $shop->id))->sum(DB::raw('price * quantity')),
                'created_at' => $o->created_at,
            ]);

        $products = Product::where('shop_id', $shop->id)->orderBy('name')->limit(200)
            ->get(['id', 'name', 'price', 'stock', 'archived_at', 'updated_at', 'image', 'prescription_required']);

        return response()->json([
            'pharmacy' => $this->shopRow($shop),
            'stats' => [
                'products' => $shop->products_count,
                'out_of_stock' => $products->where('stock', '<=', 0)->count(),
                'low_stock' => $products->whereBetween('stock', [1, \App\Models\StockReport::LOW_STOCK])->count(),
                'orders' => $orderIds->count(),
                'reservations' => Order::whereIn('id', $orderIds)->where('order_type', 'purchase')->count(),
                'revenue' => (float) DB::table('order_items')->join('products', 'products.id', '=', 'order_items.product_id')
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->where('products.shop_id', $shop->id)->where('orders.status', 'delivered')
                    ->sum(DB::raw('order_items.price * order_items.quantity')),
            ],
            'products' => $products,
            'orders' => $orders,
            'history' => $this->history($shop),
        ]);
    }

    /** Valider, refuser (motif) ou demander des documents complémentaires (§5.3). */
    public function verify(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['verified', 'rejected', 'documents_requested'])],
            'note' => ['required_unless:decision,verified', 'nullable', 'string', 'max:2000'],
        ], ['note.required_unless' => 'Indiquez le motif ou les documents demandés.']);

        $old = $shop->only(['verification_status', 'verification_note']);
        $shop->forceFill([
            'verification_status' => $data['decision'],
            'verification_note' => $data['note'] ?? null,
            'verified_at' => $data['decision'] === 'verified' ? now() : null,
            'verified_by' => $request->user()->name,
        ])->save();

        StaffAuditLog::record('pharmacy.' . $data['decision'], $shop, $old, $shop->only(['verification_status', 'verification_note']), $data['note'] ?? null);

        return response()->json(['message' => match ($data['decision']) {
            'verified' => 'Inscription validée.',
            'rejected' => 'Inscription refusée.',
            default => 'Documents complémentaires demandés.',
        }, 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    /** Suspendre (motif obligatoire) : ses produits disparaissent du site. */
    public function suspend(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        abort_if($shop->account_status === 'suspended', 422, 'Cette pharmacie est déjà suspendue.');

        $shop->forceFill(['account_status' => 'suspended', 'suspension_reason' => $data['reason']])->save();
        StaffAuditLog::record('pharmacy.suspended', $shop, ['account_status' => 'active'], ['account_status' => 'suspended'], $data['reason']);

        return response()->json(['message' => 'Pharmacie suspendue.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    public function reactivate(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        abort_if($shop->account_status === 'active', 422, 'Cette pharmacie est déjà active.');

        $shop->forceFill(['account_status' => 'active', 'suspension_reason' => null])->save();
        StaffAuditLog::record('pharmacy.reactivated', $shop, ['account_status' => 'suspended'], ['account_status' => 'active'], $data['reason']);

        return response()->json(['message' => 'Pharmacie réactivée.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    /** Informations administratives autorisées : nom et fiche (adresse, téléphone, horaires). */
    public function update(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $changes = collect($data)->only(['name', 'description'])->all();
        $old = $shop->only(array_keys($changes));
        $shop->update($changes);
        StaffAuditLog::record('pharmacy.updated', $shop, $old, $changes, $data['reason']);

        return response()->json(['message' => 'Informations mises à jour.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    private function history(Shop $shop): array
    {
        $platform = AuditLog::where('auditable_type', 'Shop')->where('auditable_id', $shop->id)->latest('created_at')->limit(30)->get()
            ->map(fn ($a) => ['source' => 'plateforme', 'at' => $a->created_at, 'actor' => $a->actor_name, 'action' => $a->event, 'old' => $a->old_values, 'new' => $a->new_values, 'reason' => null]);
        $backoffice = StaffAuditLog::where('target_type', 'Shop')->where('target_id', $shop->id)->latest('created_at')->limit(30)->get()
            ->map(fn ($a) => ['source' => 'back-office', 'at' => $a->created_at, 'actor' => $a->actor_name, 'action' => $a->action, 'old' => $a->old_values, 'new' => $a->new_values, 'reason' => $a->reason]);

        return $platform->concat($backoffice)->sortByDesc('at')->values()->all();
    }
}
