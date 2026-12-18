<?php

namespace App\Services;

use App\Models\Backoffice\CrmAccount;
use App\Models\Shop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Santé des pharmacies partenaires, d'après leur activité sur PharmaConnect :
 * commandes reçues, ventes au comptoir, mouvements de stock et connexions du titulaire.
 *
 *   actif      activité récente
 *   en_baisse  commandes des 30 derniers jours divisées par deux (au moins 4 le mois d'avant)
 *   inactif    aucune activité depuis « crm_partner_inactive_days » jours
 *
 * Quand une pharmacie bascule en « en_baisse » ou « inactif », son commercial est prévenu
 * et une relance est programmée pour le lendemain (s'il n'en a pas déjà une).
 */
class PartnerHealth
{
    /** Recalcule toutes les fiches partenaires. Renvoie le nombre d'alertes envoyées. */
    public static function refresh(): int
    {
        $alerts = 0;
        CrmAccount::whereNotNull('shop_id')->where('stage', 'actif')->whereNull('archived_at')->with('owner:id,name')
            ->chunkById(200, function ($accounts) use (&$alerts) {
                $signals = self::signals($accounts->pluck('shop_id'));
                foreach ($accounts as $a) {
                    $alerts += (int) self::apply($a, $signals[$a->shop_id] ?? null);
                }
            });
        // Les fiches qui ne sont plus partenaires n'ont plus d'état de santé.
        CrmAccount::whereNotNull('health')->where(fn ($q) => $q->where('stage', '!=', 'actif')->orWhereNotNull('archived_at'))->update(['health' => null]);

        return $alerts;
    }

    /** Activité d'une seule pharmacie (fiche), sans alerte. */
    public static function forShop(int $shopId): ?array
    {
        return self::signals(collect([$shopId]))[$shopId] ?? null;
    }

    private static function apply(CrmAccount $a, ?array $s): bool
    {
        $days = (int) Settings::get('crm_partner_inactive_days');
        $activity = $s['activity_at'] ?? null;
        // Pas encore d'activité : on compte depuis l'inscription.
        $since = $activity ?? ($a->integrated_at ? Carbon::parse($a->integrated_at) : $a->created_at);
        $health = match (true) {
            $since->lt(now()->subDays($days)) => 'inactif',
            ($s['orders_prev_30d'] ?? 0) >= 4 && ($s['orders_30d'] ?? 0) * 2 <= $s['orders_prev_30d'] => 'en_baisse',
            default => 'actif',
        };
        $before = $a->health;
        $a->update([
            'health' => $health, 'activity_at' => $activity, 'orders_30d' => $s['orders_30d'] ?? 0, 'orders_prev_30d' => $s['orders_prev_30d'] ?? 0,
            'health_checked_at' => now(),
        ]);
        // Alerte au changement d'état, pas plus d'une fois par semaine.
        if ($health === 'actif' || $health === $before || $a->health_alerted_at?->gt(now()->subDays(7))) {
            return false;
        }
        self::alert($a, $health, $since, $days);

        return true;
    }

    private static function alert(CrmAccount $a, string $health, Carbon $since, int $days): void
    {
        $text = $health === 'inactif'
            ? 'Aucune activité sur PharmaConnect depuis ' . max($days, (int) $since->diffInDays(now())) . ' jours.'
            : "Commandes en baisse : {$a->orders_30d} sur les 30 derniers jours contre {$a->orders_prev_30d} le mois précédent.";
        $a->update(['health_alerted_at' => now()]);
        Crm::log($a, 'alerte', $text);

        if ($a->followups()->where('status', 'pending')->doesntExist()) {
            Crm::schedule($a, ['type' => 'appel', 'due_at' => now()->addDay()->setTimezone('Africa/Brazzaville')->setTime(9, 0)->utc(), 'note' => 'Prendre des nouvelles : ' . lcfirst($text)], null);
            if ($a->owner_id) {
                return; // la nouvelle relance a déjà prévenu le commercial
            }
        }
        $title = $health === 'inactif' ? 'Partenaire inactif' : 'Partenaire en baisse';
        $a->owner_id
            ? StaffNotifier::toStaff($a->owner_id, 'crm', "{$title} · {$a->name}", $text, "/admin/crm/{$a->id}")
            : StaffNotifier::toPlatform('crm.supervise', 'crm', "{$title} · {$a->name}", $text, "/admin/crm/{$a->id}");
    }

    /** @return array<int, array{activity_at: ?Carbon, orders_30d: int, orders_prev_30d: int, last_order_at: ?Carbon, last_sale_at: ?Carbon, last_stock_at: ?Carbon, last_seen_at: ?Carbon}> */
    private static function signals(Collection $shopIds): array
    {
        $ids = $shopIds->filter()->unique()->values()->all();
        if (!$ids) {
            return [];
        }
        $now = now();
        $orders = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->join('products', 'products.id', '=', 'order_items.product_id')
            ->whereIn('products.shop_id', $ids)->where('orders.status', '!=', 'cancelled')->groupBy('products.shop_id')
            ->selectRaw('products.shop_id as shop, MAX(orders.created_at) as last_at, COUNT(DISTINCT CASE WHEN orders.created_at >= ? THEN orders.id END) as n30, COUNT(DISTINCT CASE WHEN orders.created_at >= ? AND orders.created_at < ? THEN orders.id END) as nprev', [$now->copy()->subDays(30), $now->copy()->subDays(60), $now->copy()->subDays(30)])
            ->get()->keyBy('shop');
        $sales = DB::table('counter_sales')->whereIn('shop_id', $ids)->groupBy('shop_id')->selectRaw('shop_id as shop, MAX(created_at) as last_at')->pluck('last_at', 'shop');
        $stock = DB::table('stock_movements')->whereIn('shop_id', $ids)->groupBy('shop_id')->selectRaw('shop_id as shop, MAX(created_at) as last_at')->pluck('last_at', 'shop');
        $seen = Shop::whereIn('id', $ids)->with('user:id,last_seen_at')->get(['id', 'user_id'])->mapWithKeys(fn ($s) => [$s->id => $s->user?->last_seen_at]);

        $date = fn ($v) => $v ? Carbon::parse($v, 'UTC') : null;
        $out = [];
        foreach ($ids as $id) {
            $o = $orders[$id] ?? null;
            $row = ['last_order_at' => $date($o?->last_at), 'last_sale_at' => $date($sales[$id] ?? null), 'last_stock_at' => $date($stock[$id] ?? null), 'last_seen_at' => $date($seen[$id] ?? null)];
            $latest = collect($row)->filter()->max();
            $out[$id] = $row + ['activity_at' => $latest, 'orders_30d' => (int) ($o->n30 ?? 0), 'orders_prev_30d' => (int) ($o->nprev ?? 0)];
        }

        return $out;
    }
}
