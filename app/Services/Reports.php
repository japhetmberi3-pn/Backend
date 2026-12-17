<?php

namespace App\Services;

use App\Http\Controllers\Backoffice\OrderController;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Order;
use App\Models\ProductBatch;
use App\Models\Shop;
use App\Models\StockReport;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rapports du back-office (§16) : chaque rapport renvoie un titre, des colonnes, des lignes et un résumé,
 * exportables en Excel (CSV) et en PDF. La période porte sur la date de création (ou de paiement).
 */
class Reports
{
    public const TYPES = [
        'orders' => 'Commandes et réservations',
        'sales' => 'Ventes par pharmacie',
        'pharmacies' => 'Pharmacies',
        'subscriptions' => 'Abonnements et paiements',
        'stock' => 'Stocks : ruptures et péremptions',
        'activity' => 'Activité des utilisateurs du back-office',
        'crm' => 'Activité commerciale',
        'calls' => 'Appels téléphoniques',
    ];

    /** Rapports qui montrent le travail de toute l'équipe : permission supplémentaire. */
    public const PERMISSIONS = ['crm' => 'crm.supervise', 'calls' => 'calls.view_all'];

    public static function build(string $type, Carbon $from, Carbon $to): array
    {
        $report = match ($type) {
            'orders' => self::orders($from, $to),
            'sales' => self::sales($from, $to),
            'pharmacies' => self::pharmacies(),
            'subscriptions' => self::subscriptions($from, $to),
            'stock' => self::stock(),
            'activity' => self::activity($from, $to),
            'crm' => self::crm($from, $to),
            'calls' => self::calls($from, $to),
        };

        return ['type' => $type, 'title' => self::TYPES[$type], 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'generated_at' => now()->toDateTimeString(), ...$report];
    }

    private static function orders(Carbon $from, Carbon $to): array
    {
        $orders = Order::with(['user:id,name', 'items.product.shop:id,name'])->whereBetween('created_at', [$from, $to])->latest()->limit(5000)->get();
        $status = ['pending' => 'En attente', 'confirmed' => 'Confirmée', 'preparing' => 'En préparation', 'shipped' => 'Expédiée', 'delivered' => 'Terminée', 'cancelled' => 'Annulée'];
        $total = fn ($o) => (float) $o->items->sum(fn ($i) => $i->price * $i->quantity);

        return [
            'columns' => ['N° de suivi', 'Date', 'Client', 'Pharmacie(s)', 'Type', 'Statut', 'Paiement', 'Montant (FCFA)'],
            'rows' => $orders->map(fn ($o) => [
                $o->tracking_number ?? '#' . $o->id, $o->created_at->format('d/m/Y H:i'), $o->user?->name ?? '—',
                $o->items->map(fn ($i) => $i->product?->shop?->name)->filter()->unique()->implode(', '),
                $o->order_type === 'purchase' ? 'Réservation' : 'Livraison', $status[$o->status] ?? $o->status, $o->payment_status ?? '—', $total($o),
            ])->all(),
            'summary' => [
                'Commandes' => $orders->count(),
                'Réservations' => $orders->where('order_type', 'purchase')->count(),
                'Terminées' => $orders->where('status', 'delivered')->count(),
                'Annulées' => $orders->where('status', 'cancelled')->count(),
                'Chiffre d’affaires (terminées, FCFA)' => $orders->where('status', 'delivered')->sum($total),
            ],
        ];
    }

    private static function sales(Carbon $from, Carbon $to): array
    {
        $rows = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')->join('shops', 'shops.id', '=', 'products.shop_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->groupBy('shops.id', 'shops.name')
            ->selectRaw('shops.name, COUNT(DISTINCT orders.id) as orders, SUM(CASE WHEN orders.status = ? THEN order_items.quantity ELSE 0 END) as units, SUM(CASE WHEN orders.status = ? THEN order_items.price * order_items.quantity ELSE 0 END) as revenue, COUNT(DISTINCT CASE WHEN orders.status = ? THEN orders.id END) as cancelled', ['delivered', 'delivered', 'cancelled'])
            ->orderByDesc('revenue')->get();

        return [
            'columns' => ['Pharmacie', 'Commandes', 'Annulées', 'Unités vendues', 'Chiffre d’affaires (FCFA)'],
            'rows' => $rows->map(fn ($r) => [$r->name, (int) $r->orders, (int) $r->cancelled, (int) $r->units, (float) $r->revenue])->all(),
            'summary' => ['Pharmacies actives sur la période' => $rows->count(), 'Chiffre d’affaires total (FCFA)' => (float) $rows->sum('revenue')],
        ];
    }

    private static function crm(Carbon $from, Carbon $to): array
    {
        $s = CrmStats::build($from, $to);

        return [
            'columns' => ['Commercial', 'Prospects en cours', 'Contacts', 'Relances faites', 'Relances en retard', 'Partenaires gagnés', 'Abandons', 'Appels', 'Minutes d’appel'],
            'rows' => array_map(fn ($r) => [$r['name'], $r['portfolio'], $r['contacts'], $r['followups_done'], $r['overdue'], $r['won'], $r['lost'], $r['calls'], (int) round($r['call_seconds'] / 60)], $s['staff']),
            'summary' => [
                'Nouveaux prospects' => $s['crm']['created'], 'Contacts' => $s['crm']['contacts'], 'Partenaires gagnés' => $s['crm']['won'], 'Abandons' => $s['crm']['lost'],
                ...$s['stages']->mapWithKeys(fn ($x) => ['Étape : ' . $x['label'] => $x['count']])->all(),
            ],
        ];
    }

    private static function calls(Carbon $from, Carbon $to): array
    {
        $calls = \App\Models\Backoffice\RingoverCall::with('staff:id,name')->whereBetween('started_at', [$from, $to])->latest('started_at')->limit(5000)->get();

        return [
            'columns' => ['Date', 'Sens', 'Contact', 'Numéro', 'Collaborateur', 'Résultat', 'Durée (s)', 'Compte rendu'],
            'rows' => $calls->map(fn ($c) => [
                $c->started_at?->format('d/m/Y H:i'), $c->direction === 'inbound' ? 'Reçu' : 'Émis', $c->contact_label ?? '—',
                \App\Support\PhoneNumber::display($c->contact_number) ?? 'Masqué', $c->staff?->name ?? '—',
                \App\Models\Backoffice\RingoverCall::STATUSES[$c->status] ?? $c->status, (int) $c->duration, $c->report ?? '',
            ])->all(),
            'summary' => [
                'Appels' => $calls->count(), 'Reçus' => $calls->where('direction', 'inbound')->count(), 'Émis' => $calls->where('direction', 'outbound')->count(),
                'Manqués' => $calls->whereIn('status', \App\Models\Backoffice\RingoverCall::MISSED)->count(), 'Durée totale (min)' => (int) round($calls->sum('duration') / 60),
            ],
        ];
    }

    private static function pharmacies(): array
    {
        $shops = Shop::with('user:id,name,email')->withCount(['products as on_sale' => fn ($q) => $q->whereNull('archived_at')])->orderBy('name')->get();
        $subs = Subscription::with('plan:id,name')->whereIn('status', ['active', 'suspended'])->get()->keyBy('shop_id');
        $verif = ['pending' => 'En attente', 'verified' => 'Validée', 'rejected' => 'Refusée', 'documents_requested' => 'Documents demandés'];

        return [
            'columns' => ['Pharmacie', 'Responsable', 'E-mail', 'Vérification', 'Compte', 'Produits en vente', 'Certifiée', 'Abonnement', 'Échéance', 'Sur la carte', 'Inscrite le'],
            'rows' => $shops->map(fn ($s) => [
                $s->name, $s->user?->name ?? '—', $s->user?->email ?? '—', $verif[$s->verification_status] ?? $s->verification_status,
                $s->account_status === 'active' ? 'Active' : 'Suspendue', (int) $s->on_sale, $s->certified_at ? 'Oui' : 'Non',
                $subs[$s->id]?->plan?->name ?? '—', isset($subs[$s->id]) ? $subs[$s->id]->ends_at->format('d/m/Y') : '—',
                $s->latitude !== null ? 'Oui' : 'Non', $s->created_at?->format('d/m/Y'),
            ])->all(),
            'summary' => [
                'Pharmacies' => $shops->count(),
                'Validées' => $shops->where('verification_status', 'verified')->count(),
                'Certifiées' => $shops->whereNotNull('certified_at')->count(),
                'Abonnées' => $subs->where('status', 'active')->count(),
                'Suspendues' => $shops->where('account_status', 'suspended')->count(),
            ],
        ];
    }

    private static function subscriptions(Carbon $from, Carbon $to): array
    {
        $payments = SubscriptionPayment::with('subscription.shop:id,name', 'subscription.plan:id,name')->whereBetween('paid_at', [$from, $to])->latest('paid_at')->get();

        return [
            'columns' => ['Date', 'Pharmacie', 'Offre', 'Montant (FCFA)', 'Moyen', 'Référence', 'Période jusqu’au', 'Enregistré par'],
            'rows' => $payments->map(fn ($p) => [
                $p->paid_at->format('d/m/Y'), $p->subscription?->shop?->name ?? '—', $p->subscription?->plan?->name ?? '—', $p->amount,
                SubscriptionPayment::METHODS[$p->method] ?? $p->method, $p->reference ?? '—', $p->period_end->format('d/m/Y'), $p->recorded_by ?? '—',
            ])->all(),
            'summary' => [
                'Encaissé sur la période (FCFA)' => (int) $payments->sum('amount'),
                'Paiements' => $payments->count(),
                'Abonnements actifs (aujourd’hui)' => Subscription::where('status', 'active')->count(),
                'Échéances sous 15 jours' => Subscription::where('status', 'active')->whereBetween('ends_at', [now()->toDateString(), now()->addDays(15)->toDateString()])->count(),
            ],
        ];
    }

    private static function stock(): array
    {
        $low = StockReport::lowStock();
        $rows = Shop::orderBy('name')->get()->map(function ($s) use ($low) {
            $products = DB::table('products')->where('shop_id', $s->id)->whereNull('archived_at');

            return [
                $s->name,
                (clone $products)->count(),
                (clone $products)->where('stock', '<=', 0)->count(),
                (clone $products)->whereBetween('stock', [1, $low])->count(),
                ProductBatch::where('shop_id', $s->id)->inStock()->whereBetween('expiry_date', [now()->toDateString(), now()->addDays(ProductBatch::alertDays())->toDateString()])->count(),
                ProductBatch::where('shop_id', $s->id)->inStock()->where('expiry_date', '<', now()->toDateString())->count(),
            ];
        });

        return [
            'columns' => ['Pharmacie', 'Produits en vente', 'En rupture', "Stock faible (≤ {$low})", 'Lots proches de la péremption (90 j)', 'Lots périmés en rayon'],
            'rows' => $rows->all(),
            'summary' => ['Produits en rupture' => $rows->sum(2), 'Produits en stock faible' => $rows->sum(3), 'Lots périmés en rayon' => $rows->sum(5)],
        ];
    }

    private static function activity(Carbon $from, Carbon $to): array
    {
        $rows = StaffAuditLog::whereBetween('created_at', [$from, $to])
            ->selectRaw('actor_name, actor_role, COUNT(*) as actions, MAX(created_at) as last_at')
            ->groupBy('actor_name', 'actor_role')->orderByDesc('actions')->get();

        return [
            'columns' => ['Utilisateur', 'Rôle', 'Actions', 'Dernière action'],
            'rows' => $rows->map(fn ($r) => [$r->actor_name ?? '—', $r->actor_role ?? '—', (int) $r->actions, Carbon::parse($r->last_at)->format('d/m/Y H:i')])->all(),
            'summary' => ['Utilisateurs actifs' => $rows->count(), 'Actions enregistrées' => (int) $rows->sum('actions')],
        ];
    }
}
