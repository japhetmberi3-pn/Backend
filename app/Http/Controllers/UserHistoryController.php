<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\UserHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Historique personnel : consulter, rechercher, effacer une entrée, un jour ou tout. Le libellé et le lien sont toujours calculés par le serveur.
 */
class UserHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'in:' . implode(',', UserHistory::TYPES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $user = $request->user();

        $base = UserHistory::where('user_id', $user->id)->retained();
        $page = (clone $base)
            ->when($v['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($v['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('label', 'like', '%' . addcslashes($s, '%_\\') . '%')->orWhere('detail', 'like', '%' . addcslashes($s, '%_\\') . '%')))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(60, ['id', 'type', 'label', 'detail', 'url', 'updated_at']);

        return response()->json([
            'items' => collect($page->items())->map(fn ($h) => [
                'id' => $h->id, 'type' => $h->type, 'label' => $h->label, 'detail' => $h->detail, 'url' => $h->url,
                'at' => $h->updated_at->toIso8601String(),
            ]),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'counts' => (clone $base)->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type'),
            'retention_days' => UserHistory::RETENTION_DAYS,
        ]);
    }

    /** Enregistre une recherche ou une consultation (appelé par le site). */
    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'type' => ['required', 'in:search,product,pharmacy'],
            'q' => ['required_if:type,search', 'nullable', 'string', 'max:100'],
            'id' => ['required_unless:type,search', 'nullable', 'integer'],
        ]);
        $user = $request->user();

        $entry = match ($v['type']) {
            'search' => UserHistory::record($user, 'search', null, $v['q'], '/recherche?q=' . rawurlencode(trim($v['q']))),
            'product' => ($p = Product::publiclyVisible()->with('shop:id,name')->find($v['id']))
                ? UserHistory::record($user, 'product', $p->id, $p->name, "/produits/{$p->id}", $p->shop?->name)
                : null,
            'pharmacy' => ($s = Shop::publiclyVisible()->find($v['id']))
                ? UserHistory::record($user, 'pharmacy', $s->id, $s->name, "/pharmacies/{$s->id}", preg_match('/^Adresse\s*:\s*(.+)$/mi', (string) $s->description, $m) ? trim($m[1]) : null)
                : null,
        };

        return response()->json(['recorded' => $entry !== null], $entry ? 201 : 200);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        UserHistory::where('user_id', $request->user()->id)->whereKey($id)->delete();

        return response()->json(['message' => 'Supprimé de l’historique.']);
    }

    /** Efface tout, ou un seul jour (?day=AAAA-MM-JJ, jour local du navigateur fourni avec son décalage). */
    public function clear(Request $request): JsonResponse
    {
        $v = $request->validate([
            'day' => ['nullable', 'date_format:Y-m-d'],
            'tz' => ['nullable', 'integer', 'between:-840,840'], // getTimezoneOffset() du navigateur, en minutes
        ]);
        $query = UserHistory::where('user_id', $request->user()->id);

        if (isset($v['day'])) {
            $offset = (int) ($v['tz'] ?? 0);
            $start = \Carbon\CarbonImmutable::parse($v['day'], 'UTC')->addMinutes($offset);
            $query->whereBetween('updated_at', [$start, $start->addDay()->subSecond()]);
        }

        $n = $query->delete();

        return response()->json(['message' => $n ? 'Historique effacé.' : 'Rien à effacer.', 'deleted' => $n]);
    }

    /** Commande passée : ajoutée à l'historique du client (appelé par OrderController). */
    public static function orderPlaced(Order $order): void
    {
        $user = $order->user;
        if (!$user) {
            return;
        }
        $order->loadMissing('items.product.shop:id,name');
        $count = $order->items->sum('quantity');
        $shops = $order->items->map(fn ($i) => $i->product?->shop?->name)->filter()->unique()->implode(', ');
        UserHistory::record($user, 'order', $order->id, "Commande #{$order->id} · {$count} produit" . ($count > 1 ? 's' : ''), "/commandes/{$order->id}", $shops ?: null);
    }
}
