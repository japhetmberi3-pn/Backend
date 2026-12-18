<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\CounterSale;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\SubscriptionPayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Comptabilité d'une officine, en partie simple (recettes / dépenses, comptes de trésorerie).
 *  - Recettes : lues dans les ventes au comptoir payées et les commandes remises (jamais ressaisies).
 *  - Dépenses : saisies, jamais supprimées (annulation avec motif), interdites sur une période clôturée.
 * Toutes les requêtes sont limitées à la pharmacie donnée.
 * $shopId NULL = comptabilité propre de MUZAYA (recettes : paiements des abonnements).
 */
class Accounting
{
    public const DEFAULT_CATEGORIES = [
        'Achats de médicaments et produits', 'Salaires et charges', 'Loyer', 'Électricité et eau', 'Téléphone et internet',
        'Transport et livraison', 'Fournitures et consommables', 'Entretien et réparations', 'Impôts et taxes', 'Frais bancaires et Mobile Money', 'Autres dépenses',
    ];

    /** Catégories de dépenses de MUZAYA (plateforme). */
    public const PLATFORM_CATEGORIES = [
        'Salaires et charges', 'Loyer', 'Hébergement et services informatiques', 'Marketing et publicité', 'Téléphone et internet',
        'Transport et déplacements', 'Fournitures et consommables', 'Honoraires (comptable, juridique)', 'Impôts et taxes', 'Frais bancaires et Mobile Money', 'Autres dépenses',
    ];

    /** Numéros de comptes SYSCOHADA proposés par défaut (modifiables dans les paramètres). */
    public const CATEGORY_CODES = [
        'Achats de médicaments et produits' => '601', 'Salaires et charges' => '661', 'Loyer' => '622', 'Électricité et eau' => '605',
        'Téléphone et internet' => '628', 'Transport et livraison' => '618', 'Transport et déplacements' => '618', 'Fournitures et consommables' => '604',
        'Entretien et réparations' => '624', 'Impôts et taxes' => '641', 'Frais bancaires et Mobile Money' => '631', 'Autres dépenses' => '658',
        'Hébergement et services informatiques' => '634', 'Marketing et publicité' => '627', 'Honoraires (comptable, juridique)' => '632',
    ];

    /** Comptes de trésorerie SYSCOHADA : caisse 571, banque 521, monnaie électronique (téléphone) 552. */
    public const ACCOUNT_CODES = ['cash' => '571', 'card' => '521', 'mtn' => '552', 'airtel' => '552'];

    /** Compte de produits : ventes de marchandises (officines), services vendus (abonnements MUZAYA). */
    public const REVENUE_CODE_OFFICINE = '701';
    public const REVENUE_CODE_PLATFORM = '706';
    /** Recettes non affectées à un compte de trésorerie : compte d'attente. */
    public const SUSPENSE_CODE = '471';

    /** Moyens de paiement des abonnements → compte de trésorerie de MUZAYA. */
    public const SUBSCRIPTION_METHOD_ACCOUNT = ['especes' => 'cash', 'virement' => 'card', 'mtn_momo' => 'mtn', 'airtel_money' => 'airtel'];

    /** Comptes créés pour chaque officine, reliés aux moyens de paiement de la caisse. */
    public const DEFAULT_ACCOUNTS = [
        ['Caisse (espèces)', 'cash', 'cash'],
        ['Banque', 'bank', 'card'],
        ['MTN Mobile Money', 'mobile', 'mtn'],
        ['Airtel Money', 'mobile', 'airtel'],
    ];

    public const TYPES = ['cash' => 'Espèces', 'bank' => 'Banque', 'mobile' => 'Mobile Money', 'other' => 'Autre'];

    /** Comptes, catégories et réglages par défaut, créés à la première ouverture (sans doublon). */
    public static function setup(?int $shopId): AccountingSetting
    {
        foreach (self::DEFAULT_ACCOUNTS as [$name, $type, $key]) {
            AccountingAccount::firstOrCreate(['shop_id' => $shopId, 'method_key' => $key], ['name' => $name, 'type' => $type, 'code' => self::ACCOUNT_CODES[$key] ?? null]);
        }
        if (!ExpenseCategory::where('shop_id', $shopId)->exists()) {
            foreach ($shopId === null ? self::PLATFORM_CATEGORIES : self::DEFAULT_CATEGORIES as $name) {
                ExpenseCategory::firstOrCreate(['shop_id' => $shopId, 'name' => $name], ['code' => self::CATEGORY_CODES[$name] ?? null]);
            }
        }

        return AccountingSetting::firstOrCreate(['shop_id' => $shopId]);
    }

    public static function settings(?int $shopId): AccountingSetting
    {
        return AccountingSetting::where('shop_id', $shopId)->first() ?? self::setup($shopId);
    }

    /** Une date tombe-t-elle dans une période clôturée ? */
    public static function isLocked(?int $shopId, string|Carbon $date): bool
    {
        $until = self::settings($shopId)->locked_until;

        return $until !== null && Carbon::parse($date)->startOfDay()->lte($until);
    }

    /** Début de l'exercice qui contient $date. */
    public static function fiscalYearStart(?int $shopId, ?Carbon $date = null): Carbon
    {
        $date ??= now();
        $month = self::settings($shopId)->fiscal_year_start_month;
        $start = $date->copy()->startOfDay()->setDate($date->year, $month, 1);

        return $start->gt($date) ? $start->subYear() : $start;
    }

    /**
     * Toutes les écritures (recettes et dépenses) d'une période, dans l'ordre chronologique.
     * Chaque écriture : date, type (recette|depense), source, pièce, libellé, catégorie, compte, montant signé.
     */
    public static function entries(?int $shopId, Carbon $from, Carbon $to): Collection
    {
        $accounts = AccountingAccount::where('shop_id', $shopId)->get();
        $byMethod = $accounts->whereNotNull('method_key')->keyBy('method_key');
        $accountFor = fn (?string $method) => $byMethod->get($method);
        $end = $to->copy()->endOfDay();

        if ($shopId === null) {
            return self::platformRevenue($accountFor, $from, $end)->concat(self::expenseEntries(null, $from, $to))
                ->sortBy(fn ($e) => $e['date']->getTimestamp())->values();
        }

        $sales = CounterSale::where('shop_id', $shopId)->where('status', 'completed')->whereBetween('created_at', [$from, $end])
            ->get(['id', 'number', 'total', 'payment_method', 'created_at'])
            ->map(fn ($s) => [
                'date' => $s->created_at, 'type' => 'recette', 'source' => 'comptoir', 'piece' => $s->number,
                'label' => 'Vente au comptoir ' . $s->number . ' · ' . (CounterSales::METHODS[$s->payment_method] ?? $s->payment_method),
                'category' => 'Ventes au comptoir', 'account' => $accountFor($s->payment_method)?->name, 'account_id' => $accountFor($s->payment_method)?->id,
                'amount' => (int) $s->total,
            ]);

        // Commandes du site remises au client : part de CETTE pharmacie (lignes de ses produits).
        $orders = DB::table('order_items')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('products.shop_id', $shopId)->where('orders.status', 'delivered')
            ->whereBetween('orders.updated_at', [$from, $end])
            ->groupBy('orders.id', 'orders.tracking_number', 'orders.payment_method', 'orders.updated_at', 'orders.discount')
            ->selectRaw('orders.id, orders.tracking_number, orders.payment_method, orders.updated_at, SUM(order_items.price * order_items.quantity) - orders.discount as total')
            ->get()
            ->map(function ($o) use ($accountFor) {
                $account = $o->payment_method === 'cash_on_delivery' ? $accountFor('cash') : null;

                return [
                    'date' => Carbon::parse($o->updated_at), 'type' => 'recette', 'source' => 'commande', 'piece' => $o->tracking_number ?? ('#' . $o->id),
                    'label' => 'Commande ' . ($o->tracking_number ?? '#' . $o->id) . ' remise · ' . ($o->payment_method === 'mobile_money' ? 'Mobile Money' : 'paiement à la remise'),
                    'category' => 'Commandes en ligne', 'account' => $account?->name, 'account_id' => $account?->id,
                    'amount' => (int) round((float) $o->total),
                ];
            });

        $expenses = self::expenseEntries($shopId, $from, $to);

        return $sales->concat($orders)->concat($expenses)->sortBy(fn ($e) => $e['date']->getTimestamp())->values();
    }

    private static function expenseEntries(?int $shopId, Carbon $from, Carbon $to): Collection
    {
        return Expense::with(['category:id,name,code', 'account:id,name,code'])->where('shop_id', $shopId)->where('status', 'recorded')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get()
            ->map(fn ($e) => [
                'date' => $e->date->copy()->setTimeFrom($e->created_at), 'type' => 'depense', 'source' => 'depense', 'piece' => $e->reference ?? ('D-' . $e->id),
                'label' => $e->label . ($e->supplier ? ' · ' . $e->supplier : ''), 'category' => $e->category?->name, 'category_code' => $e->category?->code,
                'account' => $e->account?->name, 'account_id' => $e->accounting_account_id, 'amount' => -$e->amount, 'expense_id' => $e->id,
            ]);
    }

    /** Recettes de MUZAYA : paiements d'abonnements enregistrés (hors paiements refusés ou déclarés non vérifiés). */
    private static function platformRevenue(\Closure $accountFor, Carbon $from, Carbon $end): Collection
    {
        return SubscriptionPayment::with('subscription.shop:id,name', 'subscription.plan:id,name')
            ->whereBetween('paid_at', [$from, $end])->whereNull('rejected_at')
            ->where(fn ($q) => $q->where('declared', false)->orWhereNotNull('verified_at'))
            ->get()
            ->map(function ($p) use ($accountFor) {
                $account = $accountFor(self::SUBSCRIPTION_METHOD_ACCOUNT[$p->method] ?? null);

                return [
                    'date' => $p->paid_at, 'type' => 'recette', 'source' => 'abonnement', 'piece' => $p->reference ?: ('AB-' . $p->id),
                    'label' => 'Abonnement « ' . ($p->subscription?->plan?->name ?? '?') . ' » · ' . ($p->subscription?->shop?->name ?? 'pharmacie supprimée')
                        . ' · ' . (SubscriptionPayment::METHODS[$p->method] ?? $p->method),
                    'category' => 'Abonnements', 'account' => $account?->name, 'account_id' => $account?->id,
                    'amount' => (int) $p->amount,
                ];
            });
    }

    /**
     * Écritures en partie double au format SYSCOHADA : chaque recette débite la trésorerie (571, 521, 552 ou 471 d'attente)
     * et crédite 701 / 706 ; chaque dépense débite sa charge (6xx) et crédite la trésorerie.
     */
    public static function syscohada(?int $shopId, Collection $entries): Collection
    {
        $codes = AccountingAccount::where('shop_id', $shopId)->pluck('code', 'id');
        $revenue = $shopId === null ? self::REVENUE_CODE_PLATFORM : self::REVENUE_CODE_OFFICINE;
        $lines = collect();
        foreach ($entries as $e) {
            $treasury = ($e['account_id'] ?? null) ? ($codes[$e['account_id']] ?: self::SUSPENSE_CODE) : self::SUSPENSE_CODE;
            $base = ['date' => $e['date']->format('d/m/Y'), 'piece' => $e['piece'], 'label' => $e['label']];
            if ($e['amount'] > 0) {
                $lines->push($base + ['journal' => 'VT', 'account' => $treasury, 'debit' => $e['amount'], 'credit' => 0]);
                $lines->push($base + ['journal' => 'VT', 'account' => $revenue, 'debit' => 0, 'credit' => $e['amount']]);
            } else {
                $lines->push($base + ['journal' => 'AC', 'account' => $e['category_code'] ?? '658', 'debit' => -$e['amount'], 'credit' => 0]);
                $lines->push($base + ['journal' => 'AC', 'account' => $treasury, 'debit' => 0, 'credit' => -$e['amount']]);
            }
        }

        return $lines;
    }

    /** Compte de résultat et trésorerie d'une période. */
    public static function summary(?int $shopId, Carbon $from, Carbon $to): array
    {
        $entries = self::entries($shopId, $from, $to);
        $revenue = $entries->where('type', 'recette');
        $spent = $entries->where('type', 'depense');
        $totalRevenue = (int) $revenue->sum('amount');
        $totalExpenses = (int) -$spent->sum('amount');

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'revenue' => $totalRevenue,
            'expenses' => $totalExpenses,
            'result' => $totalRevenue - $totalExpenses,
            'margin' => $totalRevenue > 0 ? round(($totalRevenue - $totalExpenses) / $totalRevenue * 100, 1) : null,
            'revenue_by_source' => $shopId === null ? [
                ['key' => 'abonnement', 'label' => 'Abonnements des pharmacies', 'total' => $totalRevenue, 'count' => $revenue->count()],
            ] : [
                ['key' => 'comptoir', 'label' => 'Ventes au comptoir', 'total' => (int) $revenue->where('source', 'comptoir')->sum('amount'), 'count' => $revenue->where('source', 'comptoir')->count()],
                ['key' => 'commande', 'label' => 'Commandes en ligne', 'total' => (int) $revenue->where('source', 'commande')->sum('amount'), 'count' => $revenue->where('source', 'commande')->count()],
            ],
            'expenses_by_category' => $spent->groupBy('category')->map(fn ($g, $name) => ['label' => $name, 'total' => (int) -$g->sum('amount'), 'count' => $g->count()])
                ->sortByDesc('total')->values(),
            'monthly' => self::monthly($entries, $from, $to),
            'treasury' => self::treasury($shopId, $to),
        ];
    }

    /** Solde de chaque compte à une date : solde d'ouverture + recettes encaissées − dépenses payées. */
    public static function treasury(?int $shopId, Carbon $at): array
    {
        $all = self::entries($shopId, Carbon::create(2000, 1, 1), $at);
        $byAccount = $all->groupBy(fn ($e) => $e['account_id'] ?? 0);

        $rows = AccountingAccount::where('shop_id', $shopId)->orderBy('id')->get()->map(fn ($a) => [
            'id' => $a->id, 'name' => $a->name, 'type' => $a->type, 'active' => $a->active,
            'opening_balance' => $a->opening_balance,
            'in' => (int) ($byAccount->get($a->id)?->where('amount', '>', 0)->sum('amount') ?? 0),
            'out' => (int) -($byAccount->get($a->id)?->where('amount', '<', 0)->sum('amount') ?? 0),
            'balance' => $a->opening_balance + (int) ($byAccount->get($a->id)?->sum('amount') ?? 0),
        ]);
        $unassigned = (int) ($byAccount->get(0)?->sum('amount') ?? 0);

        return [
            'accounts' => $rows->values(),
            // Recettes sans compte (commandes payées par Mobile Money, moyen « Autre ») : à rapprocher.
            'unassigned' => $unassigned,
            'total' => (int) $rows->sum('balance') + $unassigned,
        ];
    }

    private static function monthly(Collection $entries, Carbon $from, Carbon $to): array
    {
        $months = [];
        for ($m = $from->copy()->startOfMonth(); $m->lte($to); $m->addMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'label' => $m->locale('fr')->isoFormat('MMM YY'), 'revenue' => 0, 'expenses' => 0];
        }
        foreach ($entries as $e) {
            $k = $e['date']->format('Y-m');
            if (isset($months[$k])) {
                $e['amount'] > 0 ? $months[$k]['revenue'] += $e['amount'] : $months[$k]['expenses'] -= $e['amount'];
            }
        }

        return array_values(array_map(fn ($m) => $m + ['result' => $m['revenue'] - $m['expenses']], $months));
    }

    public static function expenseData(Expense $e): array
    {
        return [
            ...$e->only(['id', 'label', 'amount', 'supplier', 'reference', 'note', 'recorded_by', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_at']),
            'date' => $e->date->toDateString(),
            'category' => $e->category ? ['id' => $e->category->id, 'name' => $e->category->name] : null,
            'account' => $e->account ? ['id' => $e->account->id, 'name' => $e->account->name] : null,
            'locked' => self::isLocked($e->shop_id, $e->date),
        ];
    }
}
