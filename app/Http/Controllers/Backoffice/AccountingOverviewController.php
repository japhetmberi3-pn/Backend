<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Shop;
use App\Services\Accounting;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Comptabilité consolidée de toutes les officines (back-office MUZAYA, consultation seule).
 * Le détail et les saisies restent dans l'espace de chaque officine.
 */
class AccountingOverviewController extends Controller
{
    public function index(Request $request): Response
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'format' => ['nullable', 'in:json,csv'],
        ]);
        $to = (isset($v['to']) ? Carbon::parse($v['to']) : now())->startOfDay();
        $from = (isset($v['from']) ? Carbon::parse($v['from']) : $to->copy()->startOfYear())->startOfDay();
        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['from' => 'La période est limitée à un an.']);
        }

        $rows = [];
        $monthly = [];
        foreach (Shop::orderBy('name')->get(['id', 'name', 'account_status', 'certified_at']) as $shop) {
            Accounting::setup($shop->id);
            $s = Accounting::summary($shop->id, $from, $to);
            $src = collect($s['revenue_by_source'])->keyBy('key');
            $rows[] = [
                'id' => $shop->id, 'name' => $shop->name, 'account_status' => $shop->account_status,
                'certified' => $shop->certified_at !== null,
                'revenue' => $s['revenue'], 'expenses' => $s['expenses'], 'result' => $s['result'], 'margin' => $s['margin'],
                'counter' => $src['comptoir']['total'] ?? 0, 'online' => $src['commande']['total'] ?? 0,
                'treasury' => $s['treasury']['total'], 'unassigned' => $s['treasury']['unassigned'],
            ];
            foreach ($s['monthly'] as $m) {
                $monthly[$m['month']] ??= ['month' => $m['month'], 'label' => $m['label'], 'revenue' => 0, 'expenses' => 0, 'result' => 0];
                foreach (['revenue', 'expenses', 'result'] as $k) {
                    $monthly[$m['month']][$k] += $m[$k];
                }
            }
        }

        $sum = fn ($k) => (int) array_sum(array_column($rows, $k));
        $revenue = $sum('revenue');
        $totals = [
            'revenue' => $revenue, 'expenses' => $sum('expenses'), 'result' => $sum('result'),
            'margin' => $revenue > 0 ? round($sum('result') / $revenue * 100, 1) : null,
            'counter' => $sum('counter'), 'online' => $sum('online'),
            'treasury' => $sum('treasury'), 'unassigned' => $sum('unassigned'),
            'pharmacies' => count($rows), 'in_loss' => count(array_filter($rows, fn ($r) => $r['result'] < 0)),
        ];

        if (($v['format'] ?? 'json') === 'csv') {
            StaffAuditLog::record('accounting.exported', null, null, ['du' => $from->toDateString(), 'au' => $to->toDateString()]);
            $safe = fn ($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c;
            $line = fn (array $cells) => implode(';', array_map(fn ($c) => '"' . str_replace('"', '""', (string) $safe($c)) . '"', $cells)) . "\r\n";
            $out = "\xEF\xBB\xBF" . $line(['Pharmacie', 'Ventes comptoir', 'Commandes en ligne', 'Recettes', 'Dépenses', 'Résultat', 'Marge %', 'Trésorerie', 'À rapprocher']);
            foreach ($rows as $r) {
                $out .= $line([$r['name'], $r['counter'], $r['online'], $r['revenue'], $r['expenses'], $r['result'], $r['margin'] ?? '', $r['treasury'], $r['unassigned']]);
            }
            $out .= $line(['TOTAL', $totals['counter'], $totals['online'], $totals['revenue'], $totals['expenses'], $totals['result'], $totals['margin'] ?? '', $totals['treasury'], $totals['unassigned']]);
            $name = 'comptabilite-officines-' . $from->toDateString() . '-' . $to->toDateString() . '.csv';

            return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $name . '"']);
        }

        ksort($monthly);

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $totals,
            'monthly' => array_values($monthly),
            'pharmacies' => $rows,
        ]);
    }

    /** Abonnements à encaisser : échéance dans les 30 prochains jours, ou échus depuis moins de 90 jours sans renouvellement. */
    public function receivables(): \Illuminate\Http\JsonResponse
    {
        $rows = \App\Models\Subscription::with('shop:id,name', 'plan:id,name,price,duration_months')
            ->whereIn('status', ['active', 'expired'])
            ->whereBetween('ends_at', [now()->subDays(90)->toDateString(), now()->addDays(30)->toDateString()])
            ->orderBy('ends_at')->get()
            ->map(fn ($s) => [
                'id' => $s->id, 'shop' => $s->shop?->only(['id', 'name']), 'plan' => $s->plan?->name,
                'amount' => (int) ($s->plan?->price ?? 0), 'ends_at' => $s->ends_at->toDateString(), 'status' => $s->status,
                'days' => (int) now()->startOfDay()->diffInDays($s->ends_at, false),
            ]);

        return response()->json([
            'data' => $rows,
            'overdue' => ['count' => $rows->where('days', '<', 0)->count(), 'amount' => (int) $rows->where('days', '<', 0)->sum('amount')],
            'upcoming' => ['count' => $rows->where('days', '>=', 0)->count(), 'amount' => (int) $rows->where('days', '>=', 0)->sum('amount')],
        ]);
    }
}
