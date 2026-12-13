<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Historique de MA pharmacie (espace pharmacien du site) : une seule liste chronologique,
 * relue à partir des données existantes — ventes au comptoir, commandes, mouvements de stock,
 * caisse. Consultation seule : rien n'y est modifiable.
 */
class ShopHistory
{
    public const TYPES = ['vente', 'commande', 'stock', 'caisse'];

    /** Événements au-delà : on demande de resserrer la période. */
    public const MAX_EVENTS = 3000;

    public const STATUS_LABEL = [
        'pending' => 'en attente', 'confirmed' => 'confirmée', 'preparing' => 'en préparation',
        'shipped' => 'prête', 'delivered' => 'terminée', 'cancelled' => 'annulée', 'completed' => 'terminée',
    ];

    public const MOVEMENT_LABEL = [
        'entree' => 'Entrée de stock', 'sortie' => 'Sortie de stock', 'ajustement' => 'Correction du stock',
        'ajustement_site' => 'Correction du stock', 'inventaire' => 'Inventaire', 'retrait_lot' => 'Retrait de lot',
        'commande' => 'Commande client', 'commande modifiée' => 'Commande modifiée', 'annulation' => 'Commande annulée',
        'expiration' => 'Réservation expirée', 'système' => 'Système', 'vente_comptoir' => 'Vente au comptoir',
        'annulation_vente' => 'Vente annulée',
    ];

    /**
     * @return array{events: Collection, truncated: bool}
     */
    public function events(Shop $shop, CarbonImmutable $from, CarbonImmutable $to, ?string $type = null, ?int $productId = null): array
    {
        $want = fn (string $t) => $type === null || $type === $t;
        // Filtre produit : seuls les événements qui concernent ce produit.
        $events = collect();
        $limit = self::MAX_EVENTS + 1;

        if ($want('vente')) {
            $sales = DB::table('counter_sales')->where('shop_id', $shop->id)
                ->where(fn ($q) => $q->whereBetween('created_at', [$from, $to])->orWhereBetween('cancelled_at', [$from, $to]))
                ->when($productId, fn ($q) => $q->whereExists(fn ($e) => $e->from('counter_sale_items')->whereColumn('counter_sale_items.counter_sale_id', 'counter_sales.id')->where('product_id', $productId)))
                ->orderByDesc('id')->limit($limit)->get();
            $items = DB::table('counter_sale_items')->whereIn('counter_sale_id', $sales->pluck('id'))->get()->groupBy('counter_sale_id');

            foreach ($sales as $s) {
                $lines = ($items[$s->id] ?? collect())->map(fn ($i) => "{$i->name} × {$i->quantity}")->implode(', ');
                if ($s->created_at >= $from && $s->created_at <= $to) {
                    $events->push($this->event('vente', $s->created_at, "Vente {$s->number}", $lines, (int) $s->total, $s->seller_name, $s->status === 'cancelled' ? 'annulée ensuite' : null, '/pharmacie/caisse'));
                }
                if ($s->cancelled_at && $s->cancelled_at >= $from && $s->cancelled_at <= $to) {
                    $events->push($this->event('vente', $s->cancelled_at, "Vente {$s->number} annulée", $s->cancel_reason ? 'Motif : ' . $s->cancel_reason : $lines, -(int) $s->total, $s->cancelled_by, 'annulation', '/pharmacie/caisse'));
                }
            }
        }

        if ($want('commande')) {
            $orders = Order::query()
                ->whereHas('items.product', fn ($q) => $q->where('shop_id', $shop->id)->when($productId, fn ($p) => $p->whereKey($productId)))
                ->where(fn ($q) => $q->whereBetween('created_at', [$from, $to])->orWhereBetween('updated_at', [$from, $to]))
                ->with(['user:id,name', 'items' => fn ($q) => $q->whereHas('product', fn ($p) => $p->where('shop_id', $shop->id)), 'items.product:id,name,shop_id'])
                ->latest('id')->limit($limit)->get();

            foreach ($orders as $o) {
                $lines = $o->items->map(fn ($i) => ($i->product?->name ?? 'Produit supprimé') . ' × ' . $i->quantity)->implode(', ');
                $amount = (int) $o->items->sum(fn ($i) => $i->price * $i->quantity);
                $client = $o->user?->name ?? 'Client';
                if ($o->created_at >= $from && $o->created_at <= $to) {
                    $events->push($this->event('commande', $o->created_at, "Commande #{$o->id} reçue de {$client}", $lines, $amount, $client, null, '/pharmacie/commandes'));
                }
                // Dernier changement de statut (l'heure exacte des étapes intermédiaires n'est pas conservée).
                if ($o->status !== 'pending' && $o->updated_at && $o->updated_at->gt($o->created_at->addSecond()) && $o->updated_at >= $from && $o->updated_at <= $to) {
                    $label = self::STATUS_LABEL[$o->status] ?? $o->status;
                    $events->push($this->event('commande', $o->updated_at, "Commande #{$o->id} {$label}", $lines, $o->status === 'cancelled' ? 0 : $amount, null, null, '/pharmacie/commandes'));
                }
            }
        }

        if ($want('stock')) {
            $moves = DB::table('stock_movements as m')
                ->leftJoin('products as p', 'p.id', '=', 'm.product_id')
                ->where('m.shop_id', $shop->id)->whereBetween('m.created_at', [$from, $to])
                ->when($productId, fn ($q) => $q->where('m.product_id', $productId))
                ->orderByDesc('m.id')->limit($limit)
                ->get(['m.created_at', 'm.change', 'm.old_stock', 'm.new_stock', 'm.reason', 'm.note', 'm.actor_name', 'p.name']);

            foreach ($moves as $m) {
                $sign = $m->change > 0 ? '+' . $m->change : (string) $m->change;
                $what = self::MOVEMENT_LABEL[$m->reason] ?? ucfirst((string) $m->reason);
                $detail = "Stock {$m->old_stock} → {$m->new_stock}" . ($m->note ? " · {$m->note}" : '');
                $events->push($this->event('stock', $m->created_at, ($m->name ?? 'Produit supprimé') . " : {$sign}", $detail, null, $m->actor_name, $what, '/pharmacie/catalogue'));
            }
        }

        if ($want('caisse') && !$productId) {
            foreach (DB::table('cash_sessions')->where('shop_id', $shop->id)->where(fn ($q) => $q->whereBetween('opened_at', [$from, $to])->orWhereBetween('closed_at', [$from, $to]))->orderByDesc('id')->limit($limit)->get() as $c) {
                if ($c->opened_at >= $from && $c->opened_at <= $to) {
                    $events->push($this->event('caisse', $c->opened_at, 'Ouverture de caisse', 'Fond de caisse : ' . number_format($c->opening_float, 0, ',', ' ') . ' FCFA', (int) $c->opening_float, $c->opened_by, null, '/pharmacie/caisse'));
                }
                if ($c->closed_at && $c->closed_at >= $from && $c->closed_at <= $to) {
                    $gap = (int) $c->difference;
                    $events->push($this->event('caisse', $c->closed_at, 'Fermeture de caisse', 'Compté : ' . number_format((int) $c->counted_cash, 0, ',', ' ') . ' FCFA · écart ' . ($gap > 0 ? '+' : '') . number_format($gap, 0, ',', ' ') . ' FCFA', (int) $c->counted_cash, $c->closed_by, $gap === 0 ? null : 'écart', '/pharmacie/caisse'));
                }
            }
            foreach (DB::table('cash_movements')->where('shop_id', $shop->id)->whereBetween('created_at', [$from, $to])->orderByDesc('id')->limit($limit)->get() as $c) {
                $in = $c->type === 'in';
                $events->push($this->event('caisse', $c->created_at, $in ? 'Entrée d’espèces' : 'Sortie d’espèces', $c->reason, $in ? (int) $c->amount : -(int) $c->amount, $c->actor_name, null, '/pharmacie/caisse'));
            }
        }

        $events = $events->sortByDesc('at')->values();

        return ['events' => $events->take(self::MAX_EVENTS)->values(), 'truncated' => $events->count() > self::MAX_EVENTS];
    }

    private function event(string $type, mixed $at, string $title, ?string $detail, ?int $amount, ?string $actor, ?string $tag, string $url): array
    {
        return [
            'type' => $type,
            'at' => CarbonImmutable::parse($at)->toIso8601String(),
            'title' => $title,
            'detail' => $detail ?: null,
            'amount' => $amount,
            'actor' => $actor,
            'tag' => $tag,
            'url' => $url,
        ];
    }
}
