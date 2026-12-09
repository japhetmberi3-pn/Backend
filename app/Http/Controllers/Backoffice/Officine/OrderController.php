<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Models\Backoffice\StaffAuditLog;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Commandes et réservations de l'officine (§11) : consultation, confirmation, préparation,
 * remise, annulation (motif + stock libéré). Seuls les articles de CETTE pharmacie sont montrés ;
 * une commande partagée avec d'autres pharmacies reste gérée par MUZAYA.
 */
class OrderController extends OfficineController
{
    /** Étapes autorisées : on avance, on n'en saute pas, on n'en revient pas. */
    private const NEXT = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['preparing', 'cancelled'],
        'preparing' => ['shipped', 'delivered', 'cancelled'],
        'shipped' => ['delivered'],
    ];

    public function index(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['pending', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled'])],
            'type' => ['nullable', Rule::in(['purchase', 'delivery'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $q = trim($v['q'] ?? '');

        $page = $this->ordersOf($shopId)
            ->with(['user:id,name', 'items' => fn ($i) => $i->whereHas('product', fn ($p) => $p->where('shop_id', $shopId))->with('product:id,name,shop_id')])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('tracking_number', 'like', '%' . addcslashes($q, '%_\\') . '%')->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%' . addcslashes($q, '%_\\') . '%'))))
            ->when($v['status'] ?? null, fn ($w, $s) => $w->where('status', $s))
            ->when($v['type'] ?? null, fn ($w, $t) => $w->where('order_type', $t))
            ->latest()->paginate($v['per_page'] ?? 20);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($o) => $this->row($o, $shopId))]);
    }

    public function show(Request $request, int $shop, int $order): JsonResponse
    {
        $shopId = $this->shopId($request);
        $o = $this->find($shopId, $order);
        $o->load(['user:id,name', 'items' => fn ($i) => $i->whereHas('product', fn ($p) => $p->where('shop_id', $shopId))->with('product:id,name,stock,shop_id')]);

        return response()->json(['order' => [
            ...$this->row($o, $shopId),
            ...$o->only(['recipient_name', 'phone', 'city', 'neighborhood', 'address', 'address_details', 'delivery_note', 'delivery_date', 'delivery_time']),
            'items' => $o->items->map(fn ($i) => ['id' => $i->id, 'product' => $i->product?->only(['id', 'name', 'stock']), 'quantity' => $i->quantity, 'price' => (float) $i->price, 'total' => (float) $i->price * $i->quantity]),
            'history' => StaffAuditLog::where('shop_id', $shopId)->where('target_type', 'Order')->where('target_id', $o->id)->latest('id')->get(['actor_name', 'action', 'old_values', 'new_values', 'reason', 'created_at']),
        ]]);
    }

    public function updateStatus(Request $request, int $shop, int $order): JsonResponse
    {
        $shopId = $this->shopId($request);
        $o = $this->find($shopId, $order);
        $data = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'preparing', 'shipped', 'delivered', 'cancelled'])],
            'reason' => [$request->input('status') === 'cancelled' ? 'required' : 'nullable', 'string', 'min:3', 'max:500'],
        ], ['reason.required' => 'Indiquez le motif de l’annulation.']);

        if ($o->items()->whereDoesntHave('product', fn ($p) => $p->where('shop_id', $shopId))->exists()) {
            return response()->json(['message' => 'Commande partagée avec d’autres pharmacies : elle est gérée par MUZAYA.'], 422);
        }
        if (!in_array($data['status'], self::NEXT[$o->status] ?? [], true)) {
            return response()->json(['message' => 'Ce changement de statut n’est pas possible depuis « ' . $o->status . ' ».'], 422);
        }

        $old = $o->status;
        DB::connection('pharma')->transaction(function () use ($o, $data) {
            if ($data['status'] === 'cancelled') {
                foreach ($o->items()->lockForUpdate()->get() as $item) {
                    $product = Product::lockForUpdate()->find($item->product_id);
                    if ($product) {
                        Product::$movementContext = ['reason' => 'annulation', 'note' => 'Commande ' . ($o->tracking_number ?? '#' . $o->id)];
                        $product->update(['stock' => $product->stock + $item->quantity]);
                        Product::$movementContext = null;
                    }
                }
            }
            $o->update(['status' => $data['status']]);
        });
        StaffAuditLog::record('officine.order.' . $data['status'], $o, ['status' => $old], ['status' => $data['status']], $data['reason'] ?? null, 'Commande ' . ($o->tracking_number ?? '#' . $o->id));

        return response()->json(['message' => $data['status'] === 'cancelled' ? 'Commande annulée, stock libéré.' : 'Statut mis à jour.', 'order' => $this->row($o->fresh(['user', 'items.product']), $shopId)]);
    }

    /** Commande contenant un produit de CETTE pharmacie (sinon 404). */
    private function find(int $shopId, int $id): Order
    {
        return $this->ordersOf($shopId)->findOrFail($id);
    }

    private function row(Order $o, int $shopId): array
    {
        $items = $o->items->filter(fn ($i) => $i->product?->shop_id === $shopId);

        return [
            'id' => $o->id,
            'tracking_number' => $o->tracking_number,
            'client' => $o->user?->name,
            'order_type' => $o->order_type,
            'status' => $o->status,
            'payment_method' => $o->payment_method,
            'payment_status' => $o->payment_status,
            'items_count' => $items->sum('quantity'),
            'total' => (float) $items->sum(fn ($i) => $i->price * $i->quantity),
            'expires_at' => $o->order_type === 'purchase' && $o->status === 'pending' ? $o->created_at?->copy()->addHours(\App\Http\Controllers\Backoffice\OrderController::reservationHours()) : null,
            'next' => self::NEXT[$o->status] ?? [],
            'created_at' => $o->created_at,
        ];
    }
}
