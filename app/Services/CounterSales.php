<?php

namespace App\Services;

use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\CounterSale;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Caisse et vente au comptoir d'une officine (§10), partagée par l'espace pharmacie du site
 * et l'espace officine du back-office. Toutes les requêtes sont limitées à la pharmacie donnée.
 *
 * $actor = ['name' => 'Nom affiché', 'via' => 'site' | 'backoffice'].
 */
class CounterSales
{
    public const METHODS = [
        'cash' => 'Espèces',
        'mtn' => 'MTN Mobile Money',
        'airtel' => 'Airtel Money',
        'card' => 'Carte bancaire',
        'other' => 'Autre',
    ];

    /** Moyens de paiement qui exigent une référence de transaction. */
    public const NEEDS_REFERENCE = ['mtn', 'airtel'];

    public static function current(int $shopId): ?CashSession
    {
        return CashSession::where('shop_id', $shopId)->whereNull('closed_at')->latest('id')->first();
    }

    public static function open(Shop $shop, array $actor, int $float, ?string $note): CashSession
    {
        self::ensureActive($shop);
        try {
            return CashSession::create([
                'shop_id' => $shop->id, 'open_key' => $shop->id, 'opening_float' => $float,
                'opened_by' => $actor['name'], 'opened_via' => $actor['via'], 'opened_at' => now(), 'opening_note' => $note,
            ]);
        } catch (UniqueConstraintViolationException) {
            self::fail('session', 'La caisse est déjà ouverte.');
        }
    }

    /** Produits vendables de la pharmacie : nom, DCI ou code-barres exact (douchette). */
    public static function searchProducts(int $shopId, string $q): Collection
    {
        $q = trim($q);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';

        return Product::where('shop_id', $shopId)->whereNull('archived_at')
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('barcode', $q)->orWhere('name', 'like', $like)->orWhere('dci', 'like', $like)))
            ->orderByRaw('barcode = ? desc', [$q])->orderByDesc('stock')->orderBy('name')
            ->limit(20)->get()
            ->map(fn (Product $p) => [
                'id' => $p->id, 'name' => $p->name, 'dci' => $p->dci, 'dosage' => $p->dosage, 'form' => $p->form,
                'barcode' => $p->barcode, 'price' => self::money($p->price), 'stock' => (int) $p->stock,
                'prescription_required' => (bool) $p->prescription_required,
            ]);
    }

    /**
     * Enregistre une vente : prix lus en base (jamais ceux envoyés), stock vérifié et verrouillé,
     * lots décomptés (FEFO), mouvement de stock « vente_comptoir ».
     */
    public static function sell(Shop $shop, array $actor, array $data): CounterSale
    {
        self::ensureActive($shop);

        return (new Product)->getConnection()->transaction(function () use ($shop, $actor, $data) {
            $session = CashSession::where('shop_id', $shop->id)->whereNull('closed_at')->lockForUpdate()->first();
            if (!$session) {
                self::fail('session', 'Ouvrez la caisse avant d’enregistrer une vente.');
            }

            // Lignes : un même produit ajouté deux fois est regroupé.
            $wanted = collect($data['items'])->groupBy('product_id')->map(fn ($g) => (int) $g->sum('quantity'));
            $products = Product::where('shop_id', $shop->id)->whereIn('id', $wanted->keys())->lockForUpdate()->get()->keyBy('id');

            $lines = [];
            $total = 0;
            $needsPrescription = false;
            foreach ($wanted as $id => $qty) {
                $p = $products->get($id);
                if (!$p || $p->archived_at) {
                    self::fail('items', 'Un produit du panier n’est plus disponible dans cette ' . \App\Support\AppContext::shopNoun() . '.');
                }
                if ($qty > (int) $p->stock) {
                    self::fail('items', "Stock insuffisant pour « {$p->name} » : {$p->stock} en stock.");
                }
                $unit = self::money($p->price);
                $lines[] = [$p, $qty, $unit];
                $total += $unit * $qty;
                $needsPrescription = $needsPrescription || $p->prescription_required;
            }

            if ($needsPrescription && empty($data['prescription_checked'])) {
                self::fail('prescription_checked', 'Un produit est soumis à ordonnance : confirmez que l’ordonnance a été vérifiée.');
            }

            $method = $data['payment_method'];
            $received = null;
            $change = 0;
            if ($method === 'cash') {
                $received = (int) ($data['amount_received'] ?? $total);
                if ($received < $total) {
                    self::fail('amount_received', 'Le montant reçu est inférieur au total (' . number_format($total, 0, ',', ' ') . ' FCFA).');
                }
                $change = $received - $total;
            }
            $reference = trim((string) ($data['payment_reference'] ?? '')) ?: null;
            if (in_array($method, self::NEEDS_REFERENCE, true) && !$reference) {
                self::fail('payment_reference', 'Saisissez la référence de la transaction ' . self::METHODS[$method] . '.');
            }

            $seq = CounterSale::where('shop_id', $shop->id)->whereDate('created_at', today())->count() + 1;
            $sale = CounterSale::create([
                'shop_id' => $shop->id, 'cash_session_id' => $session->id,
                'number' => 'V' . now()->format('ymd') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
                'total' => $total, 'items_count' => array_sum(array_column($lines, 1)),
                'payment_method' => $method, 'amount_received' => $received, 'change_given' => $change, 'payment_reference' => $reference,
                'customer_name' => self::clean($data['customer_name'] ?? null), 'customer_phone' => self::clean($data['customer_phone'] ?? null),
                'prescription_checked' => $needsPrescription && !empty($data['prescription_checked']),
                'prescription_ref' => $needsPrescription ? self::clean($data['prescription_ref'] ?? null) : null,
                'seller_name' => $actor['name'], 'seller_via' => $actor['via'],
            ]);

            foreach ($lines as [$p, $qty, $unit]) {
                $taken = BatchStock::consume($shop->id, $p->id, $qty);
                Product::$movementContext = ['reason' => 'vente_comptoir', 'note' => 'Vente ' . $sale->number];
                $p->update(['stock' => (int) $p->stock - $qty]);
                Product::$movementContext = null;
                $sale->items()->create([
                    'product_id' => $p->id, 'name' => $p->name, 'unit_price' => $unit, 'quantity' => $qty,
                    'line_total' => $unit * $qty, 'batches' => $taken,
                ]);
            }

            return $sale->load('items');
        });
    }

    /** Annule une vente de la caisse ouverte : le stock et les lots sont remis. */
    public static function cancel(Shop $shop, array $actor, int $saleId, string $reason): CounterSale
    {
        return (new Product)->getConnection()->transaction(function () use ($shop, $actor, $saleId, $reason) {
            $sale = CounterSale::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($saleId);
            if ($sale->status === 'cancelled') {
                self::fail('sale', 'Cette vente est déjà annulée.');
            }
            if (!CashSession::whereKey($sale->cash_session_id)->whereNull('closed_at')->exists()) {
                self::fail('sale', 'La caisse de cette vente est fermée : elle ne peut plus être annulée.');
            }

            foreach ($sale->items as $item) {
                $p = Product::where('shop_id', $shop->id)->lockForUpdate()->find($item->product_id);
                if (!$p) {
                    continue;
                }
                BatchStock::restore($shop->id, $item->batches ?? []);
                Product::$movementContext = ['reason' => 'annulation_vente', 'note' => 'Annulation ' . $sale->number . ' : ' . $reason];
                $p->update(['stock' => (int) $p->stock + $item->quantity]);
                Product::$movementContext = null;
            }

            $sale->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor['name'], 'cancel_reason' => $reason]);

            return $sale->load('items');
        });
    }

    public static function movement(Shop $shop, array $actor, string $type, int $amount, string $reason): CashMovement
    {
        return (new Product)->getConnection()->transaction(function () use ($shop, $actor, $type, $amount, $reason) {
            $session = CashSession::where('shop_id', $shop->id)->whereNull('closed_at')->lockForUpdate()->first();
            if (!$session) {
                self::fail('session', 'La caisse est fermée.');
            }
            if ($type === 'out' && $amount > self::expectedCash($session)) {
                self::fail('amount', 'Il n’y a pas assez d’espèces dans la caisse pour cette sortie.');
            }

            return CashMovement::create([
                'shop_id' => $shop->id, 'cash_session_id' => $session->id, 'type' => $type, 'amount' => $amount,
                'reason' => $reason, 'actor_name' => $actor['name'],
            ]);
        });
    }

    /** Ferme la caisse : écart = espèces comptées − espèces attendues (motif obligatoire s'il y a un écart). */
    public static function close(Shop $shop, array $actor, int $counted, ?string $note): CashSession
    {
        $session = (new Product)->getConnection()->transaction(function () use ($shop, $actor, $counted, $note) {
            $session = CashSession::where('shop_id', $shop->id)->whereNull('closed_at')->lockForUpdate()->first();
            if (!$session) {
                self::fail('session', 'La caisse est déjà fermée.');
            }
            $expected = self::expectedCash($session);
            $note = self::clean($note);
            if ($counted !== $expected && mb_strlen((string) $note) < 3) {
                self::fail('closing_note', 'Il y a un écart de ' . number_format($counted - $expected, 0, ',', ' ') . ' FCFA : indiquez-en le motif.');
            }

            $session->update([
                'open_key' => null, 'closed_at' => now(), 'closed_by' => $actor['name'],
                'expected_cash' => $expected, 'counted_cash' => $counted, 'difference' => $counted - $expected, 'closing_note' => $note,
            ]);

            return $session;
        });

        // Écart de caisse : le titulaire et le comptable de l'officine sont prévenus.
        if ((int) $session->difference !== 0) {
            $diff = (int) $session->difference;
            StaffNotifier::toPharmacy($shop->id, 'officine.accounting.view', 'cash', 'Écart de caisse', ($diff > 0 ? '+' : '') . number_format($diff, 0, ',', ' ') . " FCFA à la fermeture par {$actor['name']}" . ($session->closing_note ? " : {$session->closing_note}" : ''), "/admin/officine/{$shop->id}/cash");
        }

        return $session;
    }

    /** Espèces attendues dans le tiroir : fond + ventes en espèces + entrées − sorties. */
    public static function expectedCash(CashSession $session): int
    {
        $sales = (int) CounterSale::where('cash_session_id', $session->id)->where('status', 'completed')->where('payment_method', 'cash')->sum('total');
        $in = (int) CashMovement::where('cash_session_id', $session->id)->where('type', 'in')->sum('amount');
        $out = (int) CashMovement::where('cash_session_id', $session->id)->where('type', 'out')->sum('amount');

        return $session->opening_float + $sales + $in - $out;
    }

    public static function sessionData(?CashSession $s): ?array
    {
        if (!$s) {
            return null;
        }
        $sales = CounterSale::where('cash_session_id', $s->id);
        $done = (clone $sales)->where('status', 'completed');

        return [
            'id' => $s->id, 'open' => $s->isOpen(),
            'opened_at' => $s->opened_at, 'opened_by' => $s->opened_by, 'opening_float' => $s->opening_float, 'opening_note' => $s->opening_note,
            'closed_at' => $s->closed_at, 'closed_by' => $s->closed_by, 'counted_cash' => $s->counted_cash,
            'difference' => $s->difference, 'closing_note' => $s->closing_note,
            'expected_cash' => $s->isOpen() ? self::expectedCash($s) : $s->expected_cash,
            'sales_count' => (clone $done)->count(),
            'sales_total' => (int) (clone $done)->sum('total'),
            'cancelled_count' => (clone $sales)->where('status', 'cancelled')->count(),
            'by_method' => self::byMethod($done),
            'movements' => CashMovement::where('cash_session_id', $s->id)->latest('id')->get()
                ->map(fn ($m) => $m->only(['id', 'type', 'amount', 'reason', 'actor_name', 'created_at'])),
        ];
    }

    public static function saleData(CounterSale $s): array
    {
        return [
            ...$s->only(['id', 'number', 'total', 'items_count', 'payment_method', 'amount_received', 'change_given', 'payment_reference',
                'customer_name', 'customer_phone', 'prescription_checked', 'prescription_ref', 'seller_name', 'status',
                'cancelled_at', 'cancelled_by', 'cancel_reason', 'created_at', 'cash_session_id']),
            'payment_label' => self::METHODS[$s->payment_method] ?? $s->payment_method,
            'items' => $s->relationLoaded('items') ? $s->items->map(fn ($i) => $i->only(['product_id', 'name', 'unit_price', 'quantity', 'line_total'])) : null,
        ];
    }

    /** Rapport de caisse d'une journée (§10 « rapports journaliers »). */
    public static function dayReport(Shop $shop, string $date): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $sales = CounterSale::where('shop_id', $shop->id)->whereBetween('created_at', [$day, $day->copy()->endOfDay()]);
        $done = (clone $sales)->where('status', 'completed');
        $doneIds = (clone $done)->pluck('id');

        $top = \App\Models\CounterSaleItem::whereIn('counter_sale_id', $doneIds)
            ->selectRaw('name, SUM(quantity) as qty, SUM(line_total) as amount')->groupBy('name')
            ->orderByDesc('amount')->limit(10)->get()
            ->map(fn ($r) => ['name' => $r->name, 'quantity' => (int) $r->qty, 'amount' => (int) $r->amount]);

        $count = (clone $done)->count();
        $total = (int) (clone $done)->sum('total');

        return [
            'date' => $day->toDateString(),
            'shop' => ['id' => $shop->id, 'name' => $shop->name],
            'sales_count' => $count,
            'sales_total' => $total,
            'average_basket' => $count ? (int) round($total / $count) : 0,
            'items_sold' => (int) (clone $done)->sum('items_count'),
            'cancelled_count' => (clone $sales)->where('status', 'cancelled')->count(),
            'cancelled_total' => (int) (clone $sales)->where('status', 'cancelled')->sum('total'),
            'by_method' => self::byMethod($done),
            'by_hour' => (clone $done)->get(['created_at', 'total'])->groupBy(fn ($s) => (int) $s->created_at->format('G'))
                ->map(fn ($g, $h) => ['hour' => $h, 'count' => $g->count(), 'total' => (int) $g->sum('total')])->sortKeys()->values(),
            'top_products' => $top,
            'sessions' => CashSession::where('shop_id', $shop->id)
                ->where(fn ($q) => $q->whereBetween('opened_at', [$day, $day->copy()->endOfDay()])->orWhereBetween('closed_at', [$day, $day->copy()->endOfDay()]))
                ->orderBy('opened_at')->get()->map(fn ($s) => self::sessionData($s)),
            'generated_at' => now(),
        ];
    }

    private static function byMethod($query): array
    {
        $rows = (clone $query)->selectRaw('payment_method, COUNT(*) as n, SUM(total) as amount')->groupBy('payment_method')->get()->keyBy('payment_method');

        return collect(self::METHODS)->map(fn ($label, $key) => [
            'method' => $key, 'label' => $label,
            'count' => (int) ($rows[$key]->n ?? 0), 'total' => (int) ($rows[$key]->amount ?? 0),
        ])->values()->all();
    }

    public static function money($value): int
    {
        return (int) round((float) $value);
    }

    private static function clean(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    private static function ensureActive(Shop $shop): void
    {
        if (($shop->account_status ?? 'active') !== 'active') {
            self::fail('shop', 'Cette ' . \App\Support\AppContext::shopNoun() . ' est suspendue : la caisse est indisponible.');
        }
    }

    /** @return never */
    private static function fail(string $field, string $message): void
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
