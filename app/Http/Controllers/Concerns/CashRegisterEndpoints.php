<?php

namespace App\Http\Controllers\Concerns;

use App\Models\CashSession;
use App\Models\CounterSale;
use App\Models\Shop;
use App\Services\CounterReceiptPdf;
use App\Services\CounterSales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\Response;

/**
 * Points d'entrée de la caisse, communs à l'espace pharmacie du site et à l'espace officine du back-office.
 * La classe qui l'utilise fournit la pharmacie (déjà autorisée), l'auteur et le journal.
 */
trait CashRegisterEndpoints
{
    abstract protected function cashShop(Request $request): Shop;

    /** @return array{name:string, via:string} */
    abstract protected function cashActor(Request $request): array;

    abstract protected function cashAudit(Request $request, string $action, ?\Illuminate\Database\Eloquent\Model $target, ?array $new, ?string $reason = null): void;

    public function state(Request $request): JsonResponse
    {
        $shop = $this->cashShop($request);

        return response()->json([
            'shop' => ['id' => $shop->id, 'name' => $shop->name, 'active' => ($shop->account_status ?? 'active') === 'active'],
            'session' => CounterSales::sessionData(CounterSales::current($shop->id)),
            'methods' => collect(CounterSales::METHODS)->map(fn ($label, $key) => ['value' => $key, 'label' => $label, 'needs_reference' => in_array($key, CounterSales::NEEDS_REFERENCE, true)])->values(),
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $v = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(CounterSales::searchProducts($this->cashShop($request)->id, $v['q'] ?? ''));
    }

    public function open(Request $request): JsonResponse
    {
        $v = $request->validate([
            'opening_float' => ['required', 'integer', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['opening_float.required' => 'Indiquez le fond de caisse (0 si la caisse est vide).']);
        $session = CounterSales::open($this->cashShop($request), $this->cashActor($request), (int) $v['opening_float'], $v['note'] ?? null);
        $this->cashAudit($request, 'officine.cash.opened', $session, ['fond' => $session->opening_float]);

        return response()->json(['message' => 'Caisse ouverte.', 'session' => CounterSales::sessionData($session)], 201);
    }

    public function close(Request $request): JsonResponse
    {
        $v = $request->validate([
            'counted_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'closing_note' => ['nullable', 'string', 'max:255'],
        ], ['counted_cash.required' => 'Indiquez les espèces comptées dans la caisse.']);
        $session = CounterSales::close($this->cashShop($request), $this->cashActor($request), (int) $v['counted_cash'], $v['closing_note'] ?? null);
        $this->cashAudit($request, 'officine.cash.closed', $session, ['attendu' => $session->expected_cash, 'compté' => $session->counted_cash, 'écart' => $session->difference], $session->closing_note);

        return response()->json(['message' => 'Caisse fermée.', 'session' => CounterSales::sessionData($session)]);
    }

    public function movement(Request $request): JsonResponse
    {
        $v = $request->validate([
            'type' => ['required', Rule::in(['in', 'out'])],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], ['reason.required' => 'Indiquez le motif.', 'reason.min' => 'Indiquez le motif.']);
        $m = CounterSales::movement($this->cashShop($request), $this->cashActor($request), $v['type'], (int) $v['amount'], $v['reason']);
        $this->cashAudit($request, 'officine.cash.' . ($v['type'] === 'in' ? 'deposit' : 'withdrawal'), $m, ['montant' => $m->amount], $m->reason);

        return response()->json(['message' => ($v['type'] === 'in' ? 'Entrée' : 'Sortie') . ' d’espèces enregistrée.', 'movement' => $m], 201);
    }

    public function sell(Request $request): JsonResponse
    {
        $v = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'payment_method' => ['required', Rule::in(array_keys(CounterSales::METHODS))],
            'amount_received' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'payment_reference' => ['nullable', 'string', 'max:60'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +().-]+$/'],
            'prescription_checked' => ['nullable', 'boolean'],
            'prescription_ref' => ['nullable', 'string', 'max:80'],
        ], [
            'items.required' => 'Le panier est vide.',
            'items.min' => 'Le panier est vide.',
            'customer_phone.regex' => 'Numéro de téléphone invalide.',
        ]);
        $sale = CounterSales::sell($this->cashShop($request), $this->cashActor($request), $v);
        $this->cashAudit($request, 'officine.sale.created', $sale, ['numéro' => $sale->number, 'total' => $sale->total, 'paiement' => $sale->payment_method]);

        return response()->json(['message' => 'Vente ' . $sale->number . ' enregistrée.', 'sale' => CounterSales::saleData($sale)], 201);
    }

    public function sales(Request $request): JsonResponse
    {
        $v = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'session' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['completed', 'cancelled'])],
            'q' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $shop = $this->cashShop($request);
        $page = CounterSale::with('items')->where('shop_id', $shop->id)
            ->when($v['session'] ?? null, fn ($q, $s) => $q->where('cash_session_id', $s))
            ->when(!($v['session'] ?? null), fn ($q) => $q->whereDate('created_at', $v['date'] ?? today()->toDateString()))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('number', 'like', '%' . addcslashes($t, '%_\\') . '%')->orWhere('customer_name', 'like', '%' . addcslashes($t, '%_\\') . '%')))
            ->latest('id')->paginate($v['per_page'] ?? 30);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($s) => CounterSales::saleData($s))]);
    }

    public function showSale(Request $request): JsonResponse
    {
        return response()->json(CounterSales::saleData($this->findSale($request)->load('items')));
    }

    public function cancel(Request $request): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']], ['reason.required' => 'Indiquez le motif de l’annulation.', 'reason.min' => 'Indiquez le motif de l’annulation.']);
        $sale = CounterSales::cancel($this->cashShop($request), $this->cashActor($request), $this->findSale($request)->id, $v['reason']);
        $this->cashAudit($request, 'officine.sale.cancelled', $sale, ['numéro' => $sale->number, 'total' => $sale->total], $v['reason']);

        return response()->json(['message' => 'Vente ' . $sale->number . ' annulée, stock remis.', 'sale' => CounterSales::saleData($sale)]);
    }

    /** Reçu de caisse (ticket 80 mm, PDF). */
    public function receipt(Request $request): Response
    {
        $sale = $this->findSale($request)->load('items', 'shop');

        return response(app(CounterReceiptPdf::class)->render($sale), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="recu-' . $sale->number . '.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $page = CashSession::where('shop_id', $this->cashShop($request)->id)->latest('opened_at')->paginate(20);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($s) => CounterSales::sessionData($s))]);
    }

    /** Rapport de caisse du jour, en JSON ou en PDF. */
    public function report(Request $request): Response
    {
        $v = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'format' => ['nullable', Rule::in(['json', 'pdf'])]]);
        $r = CounterSales::dayReport($this->cashShop($request), $v['date'] ?? today()->toDateString());
        if (($v['format'] ?? 'json') === 'json') {
            return response()->json($r);
        }
        $this->cashAudit($request, 'officine.cash.report_exported', null, ['date' => $r['date']]);

        return response($this->reportPdf($r), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rapport-caisse-' . $r['date'] . '.pdf"',
        ]);
    }

    private function reportPdf(array $r): string
    {
        $fmt = fn ($n) => number_format((float) $n, 0, ',', ' ') . ' FCFA';
        $report = [
            'type' => 'caisse',
            'title' => 'Rapport de caisse · ' . $r['shop']['name'],
            'from' => $r['date'], 'to' => $r['date'], 'generated_at' => $r['generated_at'],
            'summary' => [
                'Ventes' => $r['sales_count'],
                "Chiffre d'affaires" => $fmt($r['sales_total']),
                'Panier moyen' => $fmt($r['average_basket']),
                'Articles vendus' => $r['items_sold'],
                'Ventes annulées' => $r['cancelled_count'] . ' (' . $fmt($r['cancelled_total']) . ')',
                ...collect($r['by_method'])->filter(fn ($m) => $m['count'] > 0)->mapWithKeys(fn ($m) => [$m['label'] => $m['count'] . ' vente(s) · ' . $fmt($m['total'])])->all(),
                ...collect($r['sessions'])->mapWithKeys(fn ($s, $i) => ['Caisse ' . ($i + 1) => 'ouverte ' . \Illuminate\Support\Carbon::parse($s['opened_at'])->format('H:i') . ' par ' . $s['opened_by']
                    . ($s['open'] ? ' · encore ouverte' : ' · fermée ' . \Illuminate\Support\Carbon::parse($s['closed_at'])->format('H:i') . ' · attendu ' . $fmt($s['expected_cash']) . ', compté ' . $fmt($s['counted_cash']) . ', écart ' . $fmt($s['difference']))])->all(),
            ],
            'columns' => ['Produit', 'Quantité', 'Montant (FCFA)'],
            'rows' => collect($r['top_products'])->map(fn ($p) => [$p['name'], $p['quantity'], $p['amount']])->all(),
        ];
        $tempDir = storage_path('app/mpdf');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }
        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_top' => 12, 'margin_bottom' => 14, 'margin_left' => 12, 'margin_right' => 12, 'default_font' => 'dejavusans', 'tempDir' => $tempDir]);
        $mpdf->SetTitle($report['title']);
        $mpdf->WriteHTML(view('pdf.report', ['r' => $report])->render());

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /** Vente de CETTE pharmacie (paramètre de route {sale}) ; sinon 404. */
    private function findSale(Request $request): CounterSale
    {
        $id = (int) $request->route('sale');

        return CounterSale::where('shop_id', $this->cashShop($request)->id)->findOrFail($id);
    }
}
