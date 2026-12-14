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
            'amount' => (int) round($o->items->sum(fn ($i) => (float) $i->price * $i->quantity)), 'delivery_fee' => (int) $o->delivery_fee, 'delivery_method' => $o->delivery_method_name,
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
    /** Nouvelle commande à livrer : le client et l'équipe PharmaConnect (super admin, admin) sont prévenus. */
    public static function placed(Order $o): void
    {
        if ($o->order_type !== 'delivery' || $o->delivery_status === null) {
            return;
        }
        rescue(fn () => $o->user?->notify(new DeliveryNotification($o, 'placed')), report: true);
        self::notifyPlatform('Nouvelle livraison à organiser', "Commande {$o->tracking_number} à livrer à " . ($o->neighborhood ?: $o->city ?: 'domicile')
            . ($o->delivery_method_name ? " ({$o->delivery_method_name})" : '') . ' : choisissez un livreur.');
    }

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
        self::notifyPharmacy($o, $scopeShop, 'Livreur attribué', "PharmaConnect a confié la commande {$o->tracking_number} à {$c->name} ({$c->phone}).");
        $o->setRelation('courier', $c);
        rescue(fn () => $o->user?->notify(new DeliveryNotification($o, 'assigned')), report: true);
        // Le livreur ou l'agence de livraison reçoit la course sur son téléphone.
        self::notifyCourier($c, 'Nouvelle course', "Commande {$o->tracking_number} à livrer à " . ($o->neighborhood ?: $o->city ?: 'domicile') . '. Ouvrez votre espace livreur.');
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
        self::notifyPharmacy($o, $scopeShop, 'Livreur parti', ($o->courier?->name ?? 'Le livreur') . " est parti livrer la commande {$o->tracking_number} chez " . ($o->recipient_name ?: 'le client') . '.');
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
        $cash = $o->payment_method === 'cash_on_delivery' ? ' Paiement encaissé par le livreur : pensez à récupérer l’argent.' : '';
        self::notifyPlatform('Livraison remise', "La commande {$o->tracking_number} a été remise au client par " . ($o->courier?->name ?? 'le livreur') . '.');
        self::notifyPharmacy($o, $scopeShop, 'Commande livrée', "La commande {$o->tracking_number} a été remise à " . ($o->recipient_name ?: 'au client') . ' par ' . ($o->courier?->name ?? 'le livreur') . '.' . $cash);
    }

    public static function fail(Order $o, string $reason, ?int $scopeShop = null): void
    {
        abort_unless(in_array($o->delivery_status, ['assigned', 'on_the_way'], true), 422, 'Cette livraison n’est pas en cours.');
        $o->forceFill(['delivery_status' => 'failed', 'delivery_failed_reason' => $reason, 'delivery_attempts' => $o->delivery_attempts + 1])->save();
        self::audit('delivery.failed', $o, null, ['tentative' => $o->delivery_attempts], $reason, $scopeShop);
        rescue(fn () => $o->user?->notify(new DeliveryNotification($o, 'failed')), report: true);
        self::notifyPlatform('Livraison manquée', "La commande {$o->tracking_number} n’a pas pu être livrée : {$reason}.");
        self::notifyPharmacy($o, $scopeShop, 'Livraison manquée', "La commande {$o->tracking_number} n’a pas pu être livrée : {$reason}. Choisissez un nouveau passage.");
    }

    /**
     * Prévient la pharmacie (sur le site et dans le back-office) quand quelqu'un d'autre
     * qu'elle fait avancer sa livraison : le livreur depuis son espace, ou PharmaConnect.
     */
    /** Équipe PharmaConnect qui organise les livraisons (sauf la personne qui vient d'agir). */
    private static function notifyPlatform(string $title, string $message): void
    {
        $actor = auth()->user();
        \App\Services\StaffNotifier::toPlatform('deliveries.manage', 'deliveries', $title, $message, '/admin/livraisons', $actor instanceof \App\Models\Backoffice\StaffUser ? $actor->id : null);
    }

    /** Livreur ou agence : alerte sur les téléphones où son espace livreur a activé les notifications. */
    private static function notifyCourier(Courier $c, string $title, string $message): void
    {
        rescue(function () use ($c, $title, $message) {
            if (!\App\Services\WebPush::configured() || !\Illuminate\Support\Facades\Schema::connection($c->getConnectionName())->hasTable('courier_push_subscriptions')) {
                return;
            }
            foreach (\App\Models\CourierPushSubscription::where('courier_id', $c->id)->get() as $sub) {
                \App\Services\WebPush::send($sub, ['title' => $title, 'body' => $message, 'url' => '/livreur', 'tag' => 'courier-' . $c->id]);
            }
        }, report: true);
    }

    private static function notifyPharmacy(Order $o, ?int $scopeShop, string $title, string $message): void
    {
        if ($scopeShop !== null) {
            return; // la pharmacie l'a fait elle-même
        }
        foreach (self::shopIds($o) as $shopId) {
            rescue(function () use ($o, $shopId, $title, $message) {
                Shop::find($shopId)?->user?->notify(new \App\Notifications\DeliveryUpdateNotification($o, $title, $message));
                \App\Services\StaffNotifier::toPharmacy($shopId, 'officine.orders.view', 'orders', $title, $message, "/admin/officine/{$shopId}/deliveries");
            }, report: true);
        }
    }

    private static function audit(string $action, Order $o, ?array $old, ?array $new, ?string $reason, ?int $shopId): void
    {
        // Livreur dans son espace : l'action est inscrite à son nom dans le journal.
        if ($courier = request()->attributes->get('courier_actor')) {
            // Le journal ne se modifie jamais après écriture : la ligne est créée complète, en une fois.
            StaffAuditLog::create([
                'staff_user_id' => null, 'shop_id' => self::shopIds($o)[0] ?? null,
                'actor_name' => "Livreur : {$courier->name}", 'actor_role' => 'livreur',
                'action' => $action, 'target_type' => 'Order', 'target_id' => $o->id, 'target_label' => "Commande {$o->tracking_number}",
                'old_values' => $old, 'new_values' => ($new ?? []) + ['commande' => $o->tracking_number], 'reason' => $reason,
                'ip' => request()->ip(), 'user_agent' => \Illuminate\Support\Str::limit((string) request()->userAgent(), 250),
            ]);

            return;
        }
        // Pharmacien sur le site : son action est déjà tracée par le journal d'activité du site.
        if (! request()->user() instanceof \App\Models\Backoffice\StaffUser) {
            return;
        }
        // L'espace d'une officine renseigne lui-même sa pharmacie dans le journal.
        StaffAuditLog::record($action, $o, $old, ($new ?? []) + ['commande' => $o->tracking_number], $reason, "Commande {$o->tracking_number}");
    }
}
