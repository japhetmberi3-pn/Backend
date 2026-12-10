<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Models\AccountingAccount;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shop;
use App\Services\Accounting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\Response;

/**
 * Comptabilité de l'officine (back-office, routes /officine/{shop}/accounting/…).
 * Droits vérifiés par le middleware officine ; chaque modification est inscrite au journal de l'officine.
 */
class AccountingController extends OfficineController
{
    /** Comptabilité concernée : la pharmacie (vérifiée par le middleware officine). NULL = MUZAYA (voir PlatformAccountingController). */
    protected function ledger(Request $request): ?int
    {
        return $this->shopId($request);
    }

    /** Journal des actions (back-office). L'espace pharmacie du site a son propre journal d'activité. */
    protected function audit(string $action, ?\Illuminate\Database\Eloquent\Model $target = null, ?array $old = null, ?array $new = null, ?string $reason = null): void
    {
        StaffAuditLog::record($action, $target, $old, $new, $reason);
    }

    protected function auditPrefix(): string
    {
        return 'officine.';
    }

    protected function ledgerName(?int $shopId): string
    {
        return (string) Shop::whereKey($shopId)->value('name');
    }

    /** Période demandée (par défaut : de début d'exercice à aujourd'hui), au plus 366 jours. */
    private function period(Request $request, ?int $shopId): array
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $to = isset($v['to']) ? Carbon::parse($v['to']) : now();
        $from = isset($v['from']) ? Carbon::parse($v['from']) : Accounting::fiscalYearStart($shopId, $to);
        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['from' => 'La période est limitée à un an.']);
        }

        return [$from->startOfDay(), $to->startOfDay()];
    }

    public function summary(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        Accounting::setup($shopId);
        [$from, $to] = $this->period($request, $shopId);

        return response()->json(Accounting::summary($shopId, $from, $to) + [
            'fiscal_year_start' => Accounting::fiscalYearStart($shopId)->toDateString(),
            'locked_until' => Accounting::settings($shopId)->locked_until?->toDateString(),
        ]);
    }

    /** Journal des écritures (JSON, CSV pour Excel ou PDF). */
    public function journal(Request $request): Response
    {
        $shopId = $this->ledger($request);
        Accounting::setup($shopId);
        [$from, $to] = $this->period($request, $shopId);
        $v = $request->validate([
            'type' => ['nullable', Rule::in(['recette', 'depense'])],
            'account' => ['nullable', 'integer'],
            'format' => ['nullable', Rule::in(['json', 'csv', 'pdf', 'syscohada'])],
        ]);

        $entries = Accounting::entries($shopId, $from, $to)
            ->when($v['type'] ?? null, fn ($c, $t) => $c->where('type', $t))
            ->when($v['account'] ?? null, fn ($c, $a) => $c->where('account_id', (int) $a))
            ->values();
        $running = 0;
        $rows = $entries->map(function ($e) use (&$running) {
            $running += $e['amount'];

            return [...$e, 'date' => $e['date']->toIso8601String(), 'balance' => $running];
        });

        $format = $v['format'] ?? 'json';
        if ($format === 'json') {
            return response()->json([
                'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                'entries' => $rows,
                'totals' => ['revenue' => (int) $entries->where('amount', '>', 0)->sum('amount'), 'expenses' => (int) -$entries->where('amount', '<', 0)->sum('amount'), 'result' => (int) $entries->sum('amount')],
            ]);
        }

        $this->audit($this->auditPrefix() . 'accounting.exported', null, null, ['format' => $format, 'du' => $from->toDateString(), 'au' => $to->toDateString()]);
        $name = 'journal-comptable-' . $from->toDateString() . '-' . $to->toDateString();
        $table = $rows->map(fn ($r) => [
            Carbon::parse($r['date'])->format('d/m/Y'), $r['piece'], $r['label'], $r['category'] ?? '', $r['account'] ?? 'Non affecté',
            $r['amount'] > 0 ? $r['amount'] : 0, $r['amount'] < 0 ? -$r['amount'] : 0, $r['balance'],
        ]);
        $head = ['Date', 'Pièce', 'Libellé', 'Catégorie', 'Compte', 'Recette', 'Dépense', 'Cumul'];

        if ($format === 'syscohada') {
            // Écritures en partie double (comptes SYSCOHADA), à importer dans le logiciel du comptable.
            $lines = Accounting::syscohada($shopId, $entries);
            $safe = fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c;
            $out = "\xEF\xBB\xBF" . implode(';', ['Date', 'Journal', 'Pièce', 'Compte', 'Libellé', 'Débit', 'Crédit']) . "\r\n";
            foreach ($lines as $l) {
                $out .= implode(';', array_map(fn ($c) => '"' . str_replace('"', '""', (string) $safe($c)) . '"', [$l['date'], $l['journal'], $l['piece'], $l['account'], $l['label'], $l['debit'], $l['credit']])) . "\r\n";
            }

            return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="ecritures-syscohada-' . $from->toDateString() . '-' . $to->toDateString() . '.csv"']);
        }

        if ($format === 'csv') {
            // Excel (France) : point-virgule, BOM UTF-8 ; une cellule commençant par = + - @ est neutralisée.
            $safe = fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c;
            $out = "\xEF\xBB\xBF" . implode(';', $head) . "\r\n";
            foreach ($table as $line) {
                $out .= implode(';', array_map(fn ($c) => '"' . str_replace('"', '""', (string) $safe($c)) . '"', $line)) . "\r\n";
            }

            return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $name . '.csv"']);
        }

        $report = [
            'type' => 'journal', 'title' => 'Journal comptable · ' . $this->ledgerName($shopId),
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'generated_at' => now(),
            'summary' => ['Recettes' => self::fcfa($entries->where('amount', '>', 0)->sum('amount')), 'Dépenses' => self::fcfa(-$entries->where('amount', '<', 0)->sum('amount')), 'Résultat' => self::fcfa($entries->sum('amount')), 'Écritures' => $entries->count()],
            'columns' => $head, 'rows' => $table->all(),
        ];

        return response($this->pdf($report, true), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="' . $name . '.pdf"']);
    }

    /** Compte de résultat en PDF. */
    public function resultPdf(Request $request): Response
    {
        $shopId = $this->ledger($request);
        Accounting::setup($shopId);
        [$from, $to] = $this->period($request, $shopId);
        $s = Accounting::summary($shopId, $from, $to);
        $fmt = fn ($n) => self::fcfa($n);
        $rows = [
            ...collect($s['revenue_by_source'])->map(fn ($r) => ['Recettes', $r['label'], $r['count'], $r['total']])->all(),
            ['Recettes', 'TOTAL DES RECETTES', '', $s['revenue']],
            ...collect($s['expenses_by_category'])->map(fn ($r) => ['Dépenses', $r['label'], $r['count'], $r['total']])->all(),
            ['Dépenses', 'TOTAL DES DÉPENSES', '', $s['expenses']],
            ['Résultat', $s['result'] >= 0 ? 'BÉNÉFICE' : 'PERTE', '', $s['result']],
        ];
        $this->audit($this->auditPrefix() . 'accounting.exported', null, null, ['format' => 'pdf', 'document' => 'compte de résultat']);

        return response($this->pdf([
            'type' => 'resultat', 'title' => 'Compte de résultat · ' . $this->ledgerName($shopId),
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'generated_at' => now(),
            'summary' => ['Recettes' => $fmt($s['revenue']), 'Dépenses' => $fmt($s['expenses']), 'Résultat' => $fmt($s['result']), 'Marge' => $s['margin'] === null ? '—' : $s['margin'] . ' %', 'Trésorerie à la fin de la période' => $fmt($s['treasury']['total'])],
            'columns' => ['Rubrique', 'Poste', 'Opérations', 'Montant (FCFA)'], 'rows' => $rows,
        ]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="compte-de-resultat-' . $from->toDateString() . '-' . $to->toDateString() . '.pdf"']);
    }

    /* ---------- Dépenses ---------- */

    public function expenses(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        Accounting::setup($shopId);
        [$from, $to] = $this->period($request, $shopId);
        $v = $request->validate([
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['recorded', 'cancelled'])],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $base = Expense::where('shop_id', $shopId)->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->when($v['category'] ?? null, fn ($q, $c) => $q->where('expense_category_id', $c))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('label', 'like', '%' . addcslashes($t, '%_\\') . '%')
                ->orWhere('supplier', 'like', '%' . addcslashes($t, '%_\\') . '%')->orWhere('reference', 'like', '%' . addcslashes($t, '%_\\') . '%')));
        $page = (clone $base)->with(['category:id,name', 'account:id,name'])->orderByDesc('date')->orderByDesc('id')->paginate($v['per_page'] ?? 30);

        return response()->json([...$page->toArray(),
            'data' => collect($page->items())->map(fn ($e) => Accounting::expenseData($e)),
            'sum' => (int) (clone $base)->where('status', 'recorded')->sum('amount'),
        ]);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $settings = Accounting::setup($shopId);
        $v = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expense_category_id' => ['required', 'integer', Rule::exists('pharma.expense_categories', 'id')->where('shop_id', $shopId)->where('active', true)],
            'accounting_account_id' => ['required', 'integer', Rule::exists('pharma.accounting_accounts', 'id')->where('shop_id', $shopId)->where('active', true)],
            'label' => ['required', 'string', 'min:3', 'max:150'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'supplier' => ['nullable', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'date.before_or_equal' => 'Une dépense ne peut pas être datée dans le futur.',
            'expense_category_id.exists' => 'Choisissez une catégorie de cette officine.',
            'accounting_account_id.exists' => 'Choisissez un compte de cette officine.',
        ]);
        if (Accounting::isLocked($shopId, $v['date'])) {
            throw ValidationException::withMessages(['date' => 'La période est clôturée jusqu’au ' . $settings->locked_until->format('d/m/Y') . ' : aucune dépense ne peut y être saisie.']);
        }
        if ($settings->reference_required_above > 0 && $v['amount'] > $settings->reference_required_above && blank($v['reference'] ?? null)) {
            throw ValidationException::withMessages(['reference' => 'Au-delà de ' . number_format($settings->reference_required_above, 0, ',', ' ') . ' FCFA, le n° de facture est obligatoire.']);
        }

        $e = Expense::create($v + ['shop_id' => $shopId, 'recorded_by' => $request->user()->name]);
        $this->audit($this->auditPrefix() . 'expense.recorded', $e, null, ['libellé' => $e->label, 'montant' => $e->amount, 'date' => $v['date']]);

        return response()->json(['message' => 'Dépense enregistrée.', 'expense' => Accounting::expenseData($e->load('category', 'account'))], 201);
    }

    public function cancelExpense(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $v = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']], ['reason.required' => 'Indiquez le motif de l’annulation.']);
        $e = Expense::where('shop_id', $shopId)->findOrFail((int) $request->route('expense'));
        if ($e->status === 'cancelled') {
            throw ValidationException::withMessages(['expense' => 'Cette dépense est déjà annulée.']);
        }
        if (Accounting::isLocked($shopId, $e->date)) {
            throw ValidationException::withMessages(['expense' => 'Cette dépense appartient à une période clôturée : elle ne peut plus être annulée.']);
        }
        $e->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $request->user()->name, 'cancel_reason' => $v['reason']]);
        $this->audit($this->auditPrefix() . 'expense.cancelled', $e, null, ['libellé' => $e->label, 'montant' => $e->amount], $v['reason']);

        return response()->json(['message' => 'Dépense annulée.', 'expense' => Accounting::expenseData($e->load('category', 'account'))]);
    }

    /* ---------- Paramètres ---------- */

    public function settings(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $s = Accounting::setup($shopId);
        $used = Expense::where('shop_id', $shopId);

        return response()->json([
            'settings' => [
                'fiscal_year_start_month' => $s->fiscal_year_start_month,
                'locked_until' => $s->locked_until?->toDateString(),
                'reference_required_above' => $s->reference_required_above,
            ],
            'categories' => ExpenseCategory::where('shop_id', $shopId)->orderBy('name')->get()
                ->map(fn ($c) => $c->only(['id', 'name', 'code', 'active']) + ['used' => (clone $used)->where('expense_category_id', $c->id)->count()]),
            'accounts' => AccountingAccount::where('shop_id', $shopId)->orderBy('id')->get()
                ->map(fn ($a) => $a->only(['id', 'name', 'code', 'type', 'method_key', 'opening_balance', 'active'])),
            'types' => Accounting::TYPES,
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $s = Accounting::setup($shopId);
        $v = $request->validate([
            'fiscal_year_start_month' => ['sometimes', 'integer', 'between:1,12'],
            'locked_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before:today'],
            'reference_required_above' => ['sometimes', 'integer', 'min:0', 'max:1000000000'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], ['locked_until.before' => 'On ne peut verrouiller qu’une période passée (jusqu’à hier au plus tard).']);
        $reason = $v['reason'] ?? null;
        unset($v['reason']);
        // Déverrouiller (ou reculer la date) rouvre des mois déjà vérifiés : motif obligatoire.
        $reopens = array_key_exists('locked_until', $v) && $s->locked_until !== null
            && ($v['locked_until'] === null || Carbon::parse($v['locked_until'])->lt($s->locked_until));
        if ($reopens && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Indiquez pourquoi vous rouvrez une période déjà verrouillée.']);
        }
        $old = $s->only(array_keys($v));
        $s->update($v);
        $this->audit($this->auditPrefix() . 'accounting.settings', $s, $old, $v, $reason);

        return response()->json(['message' => 'Paramètres de la comptabilité enregistrés.']);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $v = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80', Rule::unique('pharma.expense_categories', 'name')->where('shop_id', $shopId)],
            'code' => ['nullable', 'string', 'regex:/^[1-9][0-9]{1,7}$/'],
        ], ['name.unique' => 'Cette catégorie existe déjà.', 'code.regex' => self::CODE_MESSAGE]);
        $c = ExpenseCategory::create(['shop_id' => $shopId, 'name' => trim($v['name']), 'code' => $v['code'] ?? null]);
        $this->audit($this->auditPrefix() . 'accounting.category', $c, null, ['nom' => $c->name]);

        return response()->json(['message' => 'Catégorie ajoutée.', 'category' => $c], 201);
    }

    public function updateCategory(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $c = ExpenseCategory::where('shop_id', $shopId)->findOrFail((int) $request->route('category'));
        $v = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80', Rule::unique('pharma.expense_categories', 'name')->where('shop_id', $shopId)->ignore($c->id)],
            'code' => ['nullable', 'string', 'regex:/^[1-9][0-9]{1,7}$/'],
            'active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'Cette catégorie existe déjà.', 'code.regex' => self::CODE_MESSAGE]);
        $old = $c->only(array_keys($v));
        $c->update($v);
        $this->audit($this->auditPrefix() . 'accounting.category', $c, $old, $v);

        return response()->json(['message' => 'Catégorie modifiée.']);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $v = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80', Rule::unique('pharma.accounting_accounts', 'name')->where('shop_id', $shopId)],
            'type' => ['required', Rule::in(array_keys(Accounting::TYPES))],
            'code' => ['nullable', 'string', 'regex:/^[1-9][0-9]{1,7}$/'],
            'opening_balance' => ['nullable', 'integer', 'min:-1000000000', 'max:1000000000'],
        ], ['name.unique' => 'Ce compte existe déjà.', 'code.regex' => self::CODE_MESSAGE]);
        $a = AccountingAccount::create($v + ['shop_id' => $shopId, 'opening_balance' => $v['opening_balance'] ?? 0]);
        $this->audit($this->auditPrefix() . 'accounting.account', $a, null, ['nom' => $a->name, 'solde d’ouverture' => $a->opening_balance]);

        return response()->json(['message' => 'Compte ajouté.', 'account' => $a], 201);
    }

    public function updateAccount(Request $request): JsonResponse
    {
        $shopId = $this->ledger($request);
        $a = AccountingAccount::where('shop_id', $shopId)->findOrFail((int) $request->route('account'));
        $v = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80', Rule::unique('pharma.accounting_accounts', 'name')->where('shop_id', $shopId)->ignore($a->id)],
            'code' => ['nullable', 'string', 'regex:/^[1-9][0-9]{1,7}$/'],
            'opening_balance' => ['sometimes', 'integer', 'min:-1000000000', 'max:1000000000'],
            'active' => ['sometimes', 'boolean'],
        ], ['code.regex' => self::CODE_MESSAGE]);
        // Un compte qui reçoit les ventes de la caisse reste actif (sinon les recettes ne seraient plus affectées).
        if (($v['active'] ?? true) === false && $a->method_key) {
            throw ValidationException::withMessages(['active' => 'Ce compte reçoit les encaissements de la caisse : il ne peut pas être désactivé.']);
        }
        $old = $a->only(array_keys($v));
        $a->update($v);
        $this->audit($this->auditPrefix() . 'accounting.account', $a, $old, $v);

        return response()->json(['message' => 'Compte modifié.']);
    }

    private const CODE_MESSAGE = 'Le n° de compte SYSCOHADA s’écrit avec 2 à 8 chiffres (ex. 622, 5711).';

    private static function fcfa($n): string
    {
        return number_format((float) $n, 0, ',', ' ') . ' FCFA';
    }

    private function pdf(array $report, bool $landscape = false): string
    {
        $tempDir = storage_path('app/mpdf');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }
        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => $landscape ? 'A4-L' : 'A4', 'margin_top' => 12, 'margin_bottom' => 14, 'margin_left' => 10, 'margin_right' => 10, 'default_font' => 'dejavusans', 'tempDir' => $tempDir]);
        $mpdf->SetTitle($report['title']);
        $mpdf->SetHTMLFooter('<table width="100%" style="font-size:7pt;color:#6b7280"><tr><td>' . e($report['title']) . '</td><td align="right">Page {PAGENO}/{nbpg}</td></tr></table>');
        $mpdf->WriteHTML(view('pdf.report', ['r' => $report])->render());

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
