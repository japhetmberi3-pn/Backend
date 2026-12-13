<?php

namespace App\Http\Controllers;

use App\Services\ShopHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Historique de MA pharmacie : consultation et export Excel (CSV), jamais de modification. */
class ShopHistoryController extends Controller
{
    public function index(Request $request, ShopHistory $history): JsonResponse|Response
    {
        $shop = $request->user()->shop()->first();
        abort_unless($shop, 404, 'Vous n’avez pas encore de ' . \App\Support\AppContext::shopNoun() . '.');

        $v = $request->validate([
            'type' => ['nullable', 'in:' . implode(',', ShopHistory::TYPES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'product_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'format' => ['nullable', 'in:csv'],
        ]);

        $to = isset($v['to']) ? CarbonImmutable::parse($v['to'])->endOfDay() : CarbonImmutable::now()->endOfDay();
        $from = isset($v['from']) ? CarbonImmutable::parse($v['from'])->startOfDay() : $to->subDays(29)->startOfDay();
        abort_if($from->diffInDays($to) > 366, 422, 'Choisissez une période d’un an au plus.');

        // Un produit d'une autre pharmacie ne donne rien (pas d'erreur révélant son existence).
        $productId = isset($v['product_id']) ? ($shop->products()->whereKey($v['product_id'])->exists() ? (int) $v['product_id'] : -1) : null;

        ['events' => $events, 'truncated' => $truncated] = $history->events($shop, $from, $to, $v['type'] ?? null, $productId);

        if (($v['format'] ?? null) === 'csv') {
            return $this->csv($events, $shop->name, $from, $to);
        }

        $perPage = 50;
        $page = (int) ($v['page'] ?? 1);

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'counts' => collect(ShopHistory::TYPES)->mapWithKeys(fn ($t) => [$t => $events->where('type', $t)->count()]),
            'total' => $events->count(),
            'truncated' => $truncated,
            'page' => $page,
            'last_page' => max(1, (int) ceil($events->count() / $perPage)),
            'events' => $events->forPage($page, $perPage)->values(),
            'products' => $shop->products()->orderBy('name')->limit(500)->get(['id', 'name']),
        ]);
    }

    private function csv($events, string $shopName, CarbonImmutable $from, CarbonImmutable $to): Response
    {
        $safe = fn ($v) => ($v = (string) $v) !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Date', 'Heure', 'Type', 'Événement', 'Détail', 'Montant (FCFA)', 'Par', 'Remarque'], ';');
        $labels = ['vente' => 'Vente', 'commande' => 'Commande', 'stock' => 'Stock', 'caisse' => 'Caisse'];
        foreach ($events as $e) {
            $at = CarbonImmutable::parse($e['at'])->setTimezone(config('app.timezone'));
            fputcsv($out, [$at->format('d/m/Y'), $at->format('H:i'), $labels[$e['type']], $safe($e['title']), $safe($e['detail']), $e['amount'] ?? '', $safe($e['actor']), $safe($e['tag'])], ';');
        }
        rewind($out);
        $name = 'historique-' . \Illuminate\Support\Str::slug($shopName) . '-' . $from->format('Ymd') . '-' . $to->format('Ymd') . '.csv';

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $name . '"']);
    }
}
