<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Commandes et réservations (§9). Réservation = commande à retirer en pharmacie (order_type « purchase »).
 * L'administration peut intervenir (statut, annulation) avec un motif ; une annulation libère le stock.
 */
class OrderController extends Controller
{
    public const STATUSES = ['pending', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled'];

    /** Délai par défaut après lequel une réservation non confirmée expire (réglable dans Paramètres). */
    public const RESERVATION_HOURS = 48;

    public static function reservationHours(): int
    {
        return (int) \App\Services\Settings::get('reservation_hours', self::RESERVATION_HOURS);
    }

    public function index(Request $request, bool $reservations = false): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'type' => ['nullable', Rule::in(['purchase', 'delivery'])],
            'payment_status' => ['nullable', Rule::in(['pending', 'paid', 'refunded'])],
            'shop_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'expired' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $q = trim($v['q'] ?? '');
        $like = '%' . addcslashes($q, '%_\\') . '%';

        $page = Order::with(['user:id,name,email', 'items.product:id,name,shop_id', 'items.product.shop:id,name'])
            ->when($reservations, fn ($w) => $w->where('order_type', 'purchase'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('tracking_number', 'like', $like)
                ->orWhere('id', ltrim($q, '#'))->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))))
            ->when($v['status'] ?? null, fn ($w, $s) => $w->where('status', $s))
            ->when(!$reservations && ($v['type'] ?? null), fn ($w) => $w->where('order_type', $v['type']))
            ->when($v['payment_status'] ?? null, fn ($w, $s) => $w->where('payment_status', $s))
            ->when($v['shop_id'] ?? null, fn ($w, $id) => $w->whereHas('items.product', fn ($p) => $p->where('shop_id', $id)))
            ->when($v['from'] ?? null, fn ($w, $d) => $w->whereDate('created_at', '>=', $d))
            ->when($v['to'] ?? null, fn ($w, $d) => $w->whereDate('created_at', '<=', $d))
            ->when($request->boolean('expired'), fn ($w) => $w->where('status', 'pending')->where('created_at', '<', now()->subHours(self::reservationHours())))
            ->latest()
            ->paginate($v['per_page'] ?? 20);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($o) => $this->row($o)),
        ]);
    }

    public function reservations(Request $request): JsonResponse
    {
        return $this->index($request, true);
    }

    public function show(Order $order): JsonResponse
    {
        $order->load(['user:id,name,email', 'items.product:id,name,shop_id,stock', 'items.product.shop:id,name']);

        return response()->json([
            'order' => [
                ...$this->row($order),
                ...$order->only(['recipient_name', 'phone', 'city', 'neighborhood', 'address', 'address_details', 'delivery_note', 'delivery_date', 'delivery_time', 'paid_at']),
                'items' => $order->items->map(fn ($i) => [
                    'id' => $i->id,
                    'product' => $i->product?->only(['id', 'name', 'stock']),
                    'shop' => $i->product?->shop?->only(['id', 'name']),
                    'quantity' => $i->quantity,
                    'price' => (float) $i->price,
                    'total' => (float) $i->price * $i->quantity,
                ]),
            ],
            'history' => AuditLog::where('auditable_type', 'Order')->where('auditable_id', $order->id)->latest('created_at')->get(['actor_name', 'event', 'old_values', 'new_values', 'created_at'])
                ->map(fn ($a) => ['source' => 'plateforme', 'actor' => $a->actor_name, 'action' => $a->event, 'old' => $a->old_values, 'new' => $a->new_values, 'reason' => null, 'at' => $a->created_at])
                ->concat(StaffAuditLog::where('target_type', 'Order')->where('target_id', $order->id)->latest('created_at')->get()
                    ->map(fn ($a) => ['source' => 'back-office', 'actor' => $a->actor_name, 'action' => $a->action, 'old' => $a->old_values, 'new' => $a->new_values, 'reason' => $a->reason, 'at' => $a->created_at]))
                ->sortByDesc('at')->values(),
        ]);
    }

    /**
     * Intervention de l'administration (motif obligatoire). Annuler libère le stock réservé ;
     * une commande annulée ou terminée ne peut plus changer de statut.
     */
    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        abort_if(in_array($order->status, ['cancelled', 'delivered'], true), 422, 'Une commande annulée ou terminée ne peut plus être modifiée.');
        abort_if($order->status === $data['status'], 422, 'La commande a déjà ce statut.');

        $old = $order->status;

        DB::transaction(function () use ($order, $data) {
            if ($data['status'] === 'cancelled') {
                // Libération du stock réservé.
                foreach ($order->items()->lockForUpdate()->get() as $item) {
                    Product::whereKey($item->product_id)->first()?->increment('stock', $item->quantity);
                }
            }
            $order->update(['status' => $data['status']]);
        });

        StaffAuditLog::record($data['status'] === 'cancelled' ? 'order.cancelled' : 'order.status_changed', $order, ['status' => $old], ['status' => $data['status']], $data['reason'], 'Commande ' . ($order->tracking_number ?? '#' . $order->id));

        return response()->json(['message' => $data['status'] === 'cancelled' ? 'Commande annulée, stock libéré.' : 'Statut mis à jour.', 'order' => $this->row($order->fresh(['user', 'items.product.shop']))]);
    }

    private function row(Order $o): array
    {
        return [
            'id' => $o->id,
            'tracking_number' => $o->tracking_number,
            'client' => $o->user?->only(['id', 'name', 'email']),
            'pharmacies' => $o->items->map(fn ($i) => $i->product?->shop?->only(['id', 'name']))->filter()->unique('id')->values(),
            'items_count' => $o->items->sum('quantity'),
            'total' => (float) $o->items->sum(fn ($i) => $i->price * $i->quantity),
            'order_type' => $o->order_type,
            'status' => $o->status,
            'payment_method' => $o->payment_method,
            'payment_status' => $o->payment_status,
            'expired' => $o->order_type === 'purchase' && $o->status === 'pending' && $o->created_at?->lt(now()->subHours(self::reservationHours())),
            'created_at' => $o->created_at,
            'updated_at' => $o->updated_at,
        ];
    }
}
