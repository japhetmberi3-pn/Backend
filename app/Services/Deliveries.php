<?php

namespace App\Services;

use App\Models\Backoffice\StaffAuditLog;
use App\Models\Courier;
use App\Models\Order;
use App\Models\Shop;
use App\Notifications\DeliveryNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Organisation des livraisons à domicile, commune au back-office PharmaConnect et à l'espace
 * de chaque pharmacie : attribuer un livreur, départ, remise contre le code du client, échec.
 */
class Deliveries
{
    public const LABELS = ['to_assign' => 'À organiser', 'assigned' => 'Livreur attribué', 'on_the_way' => 'En route', 'delivered' => 'Livrée', 'failed' => 'Livraison manquée'];

    /** Commandes livrées à domicile, éventuellement d'une seule pharmacie. */
    public static function query(?int $shopId = null): Builder
    {
        return Order::where('order_type', 'delivery')->whereNotNull('delivery_status')
            ->when($shopId, fn ($q) => $q->whereHas('items.product', fn ($p) => $p->where('shop_id', $shopId)));
    }

    /** Pharmacies d'une commande (souvent une seule). */
    public static function shopIds(Order $o): array
    {
        return $o->items()->join('products', 'products.id', '=', 'order_items.product_id')->distinct()->pluck('products.shop_id')->filter()->values()->all();
    }

    public static function row(Order $o, $shops): array
    {
        $ids = $o->items->pluck('product.shop_id')->filter()->unique()->values();

        return [
            'id' => $o->id,
            'tracking_number' => $o->tracking_number,
            'status' => $o->status,
            'delivery_status' => $o->delivery_status,
            'client' => $o->recipient_name ?: $o->user?->name,
            'phone' => $o->phone,
            'city' => $o->city, 'neighborhood' => $o->neighborhood, 'address' => $o->address, 'address_details' => $o->address_details,
            'latitude' => $o->latitude !== null ? (float) $o->latitude : null, 'longitude' => $o->longitude !== null ? (float) $o->longitude : null,
            'delivery_date' => $o->delivery_date ? (string) $o->delivery_date : null, 'delivery_time' => $o->delivery_time ? substr((string) $o->delivery_time, 0, 5) : null,
            'delivery_note' => $o->delivery_note,
            'payment_method' => $o->payment_method, 'payment_status' => $o->payment_status,
            'amount' => (int) round($o->items->sum(fn ($i) => (float) $i->price * $i->quantity)), 'delivery_fee' => (int) $o->delivery_fee,
            'items_count' => (int) $o->items->sum('quantity'),
            'pharmacies' => $ids->map(fn ($id) => ['id' => $id, 'name' => $shops[$id] ?? "Pharmacie #{$id}"])->all(),
            'courier' => $o->courier?->only(['id', 'name', 'phone', 'vehicle']),
            'assigned_at' => $o->assigned_at, 'out_for_delivery_at' => $o->out_for_delivery_at, 'delivered_at' => $o->delivered_at,
            'failed_reason' => $o->delivery_failed_reason, 'attempts' => (int) $o->delivery_attempts,
            'created_at' => $o->created_at,
        ];
    }

    public static function rows($orders): array
    {
        $shops = Shop::whereIn('id', $orders->flatMap(fn ($o) => $o->items->pluck('product.shop_id'))->filter()->unique())->pluck('name', 'id');

        return $orders->map(fn ($o) => self::row($o, $shops))->all();
    }

    /** Un livreur de PharmaConnect, ou un livreur de la pharmacie de la commande. */
    public static function assign(Order $o, Courier $c, ?int $scopeShop = null): void
    {
        abort_unless($c->active, 422, 'Ce livreur est désactivé.');
        abort_if(in_array($o->status, ['cancelled', 'delivered'], true), 422, 'Cette commande est terminée ou annulée.');
        abort_unless(in_array($o->delivery_status, ['to_assign', 'assigned', 'failed'], true), 422, 'Le livreur est déjà en route : terminez d’abord cette livraison.');
        if ($c->shop_id !== null) {
            abort_unless(in_array($c->shop_id, self::shopIds($o), true), 422, 'Ce livreur appartient à une autre pharmacie.');
        }
        abort_if($scopeShop !== null && $c->shop_id !== null && $c->shop_id !== $scopeShop, 403);

        $old = $o->courier?->name;
        $o->forceFill(['courier_id' => $c->id, 'delivery_status' => 'assigned', 'assigned_at' => now(), 'delivery_failed_reason' => null])->save();
        self::audit('delivery.assigned', $o, $old ? ['livreur' => $old] : null, ['livreur' => $c->name], null, $scopeShop);
    }

    /** Le livreur part : la commande doit avoir été confirmée par la pharmacie. */
    public static function depart(Order $o, ?int $scopeShop = null): void
    {
        abort_unless($o->delivery_status === 'assigned' && $o->courier_id, 422, 'Attribuez d’abord un livreur.');
        abort_unless(in_array($o->status, ['confirmed', 'preparing', 'shipped'], true), 422, 'La pharmacie doit d’abord confirmer la commande.');

        DB::connection($o->getConnectionName())->transaction(function () use ($o) {
            $o->forceFill(['delivery_status' => 'on_the_way', 'out_for_delivery_at' => now()])->save();
            if ($o->status !== 'shipped') {
                $o->forceFill(['status' => 'shipped'])->saveQuietly(); // le client reçoit la notification de livraison (avec le code), pas celle « prête »
            }
        });
        self::audit('delivery.on_the_way', $o, null, ['livreur' => $o->courier?->name], null, $scopeShop);
        rescue(fn () => $o->user?->notify(new DeliveryNotification($o->fresh('courier'), 'on_the_way')), report: true);
    }

    /** Remise au client contre son code (ou sans code, avec un motif). */
    public static function deliver(Order $o, ?string $code, ?string $withoutCodeReason, ?int $scopeShop = null): void
    {
        abort_unless($o->delivery_status === 'on_the_way', 422, 'Cette commande n’est pas en route.');
        if (blank($withoutCodeReason)) {
            abort_unless($code !== null && hash_equals((string) $o->delivery_code, trim($code)), 422, 'Code incorrect : demandez au client le code reçu sur PharmaConnect.');
        }

        DB::connection($o->getConnectionName())->transaction(function () use ($o) {
            $o->forceFill(['delivery_status' => 'delivered', 'delivered_at' => now()])->save();
            // Paiement à la livraison : encaissé par le livreur à la remise.
            if ($o->payment_method === 'cash_on_delivery' && $o->payment_status !== 'paid') {
                $o->forceFill(['payment_status' => 'paid', 'paid_at' => now()]);
            }
            $o->forceFill(['status' => 'delivered'])->save();
        });
        self::audit('delivery.delivered', $o, null, ['code' => blank($withoutCodeReason) ? 'vérifié' : 'sans code'], $withoutCodeReason, $scopeShop);
    }

    public static function fail(Order $o, string $reason, ?int $scopeShop = null): void
    {
        abort_unless(in_array($o->delivery_status, ['assigned', 'on_the_way'], true), 422, 'Cette livraison n’est pas en cours.');
        $o->forceFill(['delivery_status' => 'failed', 'delivery_failed_reason' => $reason, 'delivery_attempts' => $o->delivery_attempts + 1])->save();
        self::audit('delivery.failed', $o, null, ['tentative' => $o->delivery_attempts], $reason, $scopeShop);
        rescue(fn () => $o->user?->notify(new DeliveryNotification($o, 'failed')), report: true);
    }

    private static function audit(string $action, Order $o, ?array $old, ?array $new, ?string $reason, ?int $shopId): void
    {
        // Pharmacien sur le site : son action est déjà tracée par le journal d'activité du site.
        if (! request()->user() instanceof \App\Models\Backoffice\StaffUser) {
            return;
        }
        // L'espace d'une officine renseigne lui-même sa pharmacie dans le journal.
        StaffAuditLog::record($action, $o, $old, ($new ?? []) + ['commande' => $o->tracking_number], $reason, "Commande {$o->tracking_number}");
    }
}
