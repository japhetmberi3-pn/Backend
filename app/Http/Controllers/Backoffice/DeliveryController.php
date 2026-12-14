<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Courier;
use App\Models\Order;
use App\Services\Deliveries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Livraisons, vues par PharmaConnect (toutes les pharmacies) ou par une officine
 * (scope() renvoie alors sa pharmacie : ses commandes, ses livreurs + ceux de PharmaConnect).
 */
class DeliveryController extends Controller
{
    protected function scope(Request $request): ?int
    {
        return null;
    }

    public function index(Request $request): JsonResponse
    {
        $shop = $this->scope($request);
        $v = $request->validate([
            'tab' => ['nullable', Rule::in(['todo', 'ongoing', 'done', 'all'])],
            'shop_id' => ['nullable', 'integer'],
            'courier_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $base = fn () => Deliveries::query($shop ?? ($v['shop_id'] ?? null))->whereNot('status', 'cancelled');
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        $page = Deliveries::query($shop ?? ($v['shop_id'] ?? null))
            ->with(['user:id,name', 'courier', 'items.product:id,shop_id'])
            ->when(($v['tab'] ?? 'todo') === 'todo', fn ($q) => $q->whereIn('delivery_status', ['to_assign', 'failed'])->whereNot('status', 'cancelled'))
            ->when(($v['tab'] ?? 'todo') === 'ongoing', fn ($q) => $q->whereIn('delivery_status', ['assigned', 'on_the_way'])->whereNot('status', 'cancelled'))
            ->when(($v['tab'] ?? 'todo') === 'done', fn ($q) => $q->where(fn ($w) => $w->where('delivery_status', 'delivered')->orWhere('status', 'cancelled')))
            ->when($v['courier_id'] ?? null, fn ($q, $id) => $q->where('courier_id', $id))
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('tracking_number', 'like', $like)->orWhere('recipient_name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('neighborhood', 'like', $like)))
            ->orderByRaw("FIELD(delivery_status, 'failed', 'to_assign', 'assigned', 'on_the_way', 'delivered')")
            ->orderBy('delivery_date')->orderBy('delivery_time')->latest('id')
            ->paginate(30);

        return response()->json([
            ...$page->toArray(),
            'data' => Deliveries::rows(collect($page->items())),
            'counts' => [
                'to_assign' => $base()->where('delivery_status', 'to_assign')->count(),
                'failed' => $base()->where('delivery_status', 'failed')->count(),
                'ongoing' => $base()->whereIn('delivery_status', ['assigned', 'on_the_way'])->count(),
                'delivered_today' => $base()->where('delivery_status', 'delivered')->where('delivered_at', '>=', now()->startOfDay())->count(),
            ],
            'couriers' => $this->couriersQuery($shop)->where('active', true)->orderBy('name')->get(['id', 'name', 'phone', 'vehicle', 'shop_id']),
        ]);
    }

    /** Une livraison, avec ses articles et les pharmacies : sert au bon de livraison imprimable. */
    public function show(Request $request): JsonResponse
    {
        $o = $this->find($request)->load(['items.product', 'user', 'courier']);
        $row = Deliveries::rows(collect([$o]))[0];
        $scope = $this->scope($request);
        $shops = \App\Models\Shop::whereIn('id', collect($row['pharmacies'])->pluck('id'))->get()->keyBy('id');
        $details = new class { use \App\Http\Controllers\Backoffice\Concerns\ShopDetails { details as public; } };

        return response()->json([
            ...$row,
            'courier' => $o->courier?->only(['id', 'name', 'phone', 'vehicle', 'plate_number', 'kind']),
            'pharmacies' => collect($row['pharmacies'])->map(fn ($p) => $p + collect($details->details($shops[$p['id']]->description ?? null))->only(['address', 'phone'])->all())->all(),
            'items' => $o->items
                ->filter(fn ($i) => $scope === null || (int) $i->product?->shop_id === $scope)
                ->map(fn ($i) => ['name' => $i->product?->name ?? 'Article', 'quantity' => (int) $i->quantity, 'price' => (int) round((float) $i->price)])->values(),
            'tracking_number' => $o->tracking_number,
            'created_at' => $o->created_at,
        ]);
    }

    public function assign(Request $request): JsonResponse
    {
        $o = $this->find($request);
        $data = $request->validate(['courier_id' => ['required', 'integer']]);
        $courier = $this->couriersQuery($this->scope($request))->findOrFail($data['courier_id']);
        Deliveries::assign($o, $courier, $this->scope($request));

        return response()->json(['message' => "{$courier->name} livrera la commande {$o->tracking_number}."]);
    }

    public function depart(Request $request): JsonResponse
    {
        $o = $this->find($request);
        Deliveries::depart($o, $this->scope($request));

        return response()->json(['message' => 'Livraison en route : le client est prévenu, avec son code de remise.']);
    }

    public function deliver(Request $request): JsonResponse
    {
        $o = $this->find($request);
        $data = $request->validate(['code' => ['nullable', 'string', 'max:6'], 'without_code_reason' => ['nullable', 'string', 'min:5', 'max:255']]);
        Deliveries::deliver($o, $data['code'] ?? null, $data['without_code_reason'] ?? null, $this->scope($request));

        return response()->json(['message' => "Commande {$o->tracking_number} livrée."]);
    }

    public function fail(Request $request): JsonResponse
    {
        $o = $this->find($request);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        Deliveries::fail($o, $data['reason'], $this->scope($request));

        return response()->json(['message' => 'Livraison manquée enregistrée : vous pourrez la reprogrammer en attribuant à nouveau un livreur.']);
    }

    // ── Transporteurs ──────────────────────────────────────────

    public function couriers(Request $request): JsonResponse
    {
        $shop = $this->scope($request);
        $list = $this->couriersQuery($shop)->orderByDesc('active')->orderBy('name')->get();
        $stats = $this->courierStats($shop, $list->pluck('id')->all());

        return response()->json($list->map(fn ($c) => $this->courierRow($c, $shop, $stats[$c->id] ?? null))->values());
    }

    /** Fiche d'un transporteur : ses chiffres et ses 30 dernières courses (de cette pharmacie, ou toutes pour PharmaConnect). */
    public function showCourier(Request $request): JsonResponse
    {
        $shop = $this->scope($request);
        $c = $this->couriersQuery($shop)->findOrFail((int) $request->route('courier'));
        $orders = Deliveries::query($shop)->where('courier_id', $c->id)->with(['items.product', 'user'])->latest('id')->limit(30)->get();

        return response()->json([
            'courier' => $this->courierRow($c, $shop, $this->courierStats($shop, [$c->id])[$c->id] ?? null),
            'deliveries' => Deliveries::rows($orders),
        ]);
    }

    public function storeCourier(Request $request): JsonResponse
    {
        $c = Courier::create([...$request->validate($this->courierRules()), 'shop_id' => $this->scope($request), 'active' => true]);

        return response()->json(['message' => "{$c->name} est ajouté aux transporteurs.", 'courier' => $c], 201);
    }

    public function updateCourier(Request $request): JsonResponse
    {
        $courier = $this->ownCourier($request);
        $rules = collect($this->courierRules())->map(fn ($r) => ['sometimes', ...$r])->all();
        $courier->update($request->validate([...$rules, 'active' => ['sometimes', 'boolean']]));

        return response()->json(['message' => 'Transporteur mis à jour.', 'courier' => $courier]);
    }

    /** Supprimer : seulement un transporteur qui n'a jamais livré (sinon on le désactive, pour garder l'historique). */
    public function destroyCourier(Request $request): JsonResponse
    {
        $courier = $this->ownCourier($request);
        abort_if(Order::where('courier_id', $courier->id)->exists(), 422, "{$courier->name} a déjà des livraisons enregistrées : désactivez-le plutôt, pour garder l’historique.");
        $courier->delete();

        return response()->json(['message' => "{$courier->name} est supprimé."]);
    }

    /** Le transporteur a remis à la pharmacie l'argent encaissé chez les clients (paiement à la livraison). */
    public function settleCourier(Request $request): JsonResponse
    {
        $shop = $this->scope($request);
        $c = $this->couriersQuery($shop)->findOrFail((int) $request->route('courier'));
        $orders = $this->cashToRemit($shop)->where('courier_id', $c->id)->with('items')->get();
        abort_if($orders->isEmpty(), 422, "{$c->name} n’a aucun encaissement à remettre.");
        $total = $orders->sum(fn ($o) => $this->orderCash($o));
        Order::whereIn('id', $orders->pluck('id'))->update(['cash_remitted_at' => now()]);

        return response()->json(['message' => "{$c->name} a remis " . number_format($total, 0, ',', ' ') . " FCFA ({$orders->count()} livraison" . ($orders->count() > 1 ? 's' : '') . ').', 'total' => $total]);
    }

    /**
     * Espace livreur : crée (ou remplace) son lien personnel et son code PIN.
     * L'ancien lien et le téléphone déjà connecté cessent aussitôt de fonctionner.
     * Le lien et le PIN ne sont montrés qu'une fois.
     */
    public function createAccess(Request $request): JsonResponse
    {
        $courier = $this->ownCourier($request);
        abort_unless($courier->active, 422, 'Réactivez d’abord ce transporteur.');
        $data = $request->validate(['pin' => ['nullable', 'regex:/^\d{4,6}$/']]);
        $link = \Illuminate\Support\Str::random(48);
        $pin = $data['pin'] ?? str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $courier->forceFill([
            'access_hash' => hash('sha256', $link), 'pin_hash' => \Illuminate\Support\Facades\Hash::make($pin), 'pin_failures' => 0,
            'session_hash' => null, 'session_expires_at' => null, 'access_created_at' => now(),
        ])->save();
        $url = rtrim((string) config('pharma.frontend_url'), '/') . '/livreur?c=' . $link;

        return response()->json([
            'message' => "Accès créé pour {$courier->name}.",
            'url' => $url, 'pin' => $pin,
        ]);
    }

    /** Coupe l'accès du livreur à son espace (lien, PIN et téléphone connecté). */
    public function revokeAccess(Request $request): JsonResponse
    {
        $courier = $this->ownCourier($request);
        $courier->forceFill(['access_hash' => null, 'pin_hash' => null, 'pin_failures' => 0, 'session_hash' => null, 'session_expires_at' => null])->save();

        return response()->json(['message' => "{$courier->name} n’a plus accès à son espace livreur."]);
    }

    private function ownCourier(Request $request): Courier
    {
        $courier = Courier::findOrFail((int) $request->route('courier'));
        abort_unless($courier->shop_id === $this->scope($request), 403, 'Ce transporteur est géré par ' . ($courier->shop_id ? 'sa pharmacie' : 'PharmaConnect') . '.');

        return $courier;
    }

    private function courierRow(Courier $c, ?int $shop, ?array $s): array
    {
        return [
            ...$c->only(['id', 'kind', 'name', 'contact_name', 'phone', 'vehicle', 'plate_number', 'id_number', 'zone', 'fee_per_delivery', 'notes', 'active', 'shop_id']),
            'own' => $shop === null ? $c->shop_id === null : $c->shop_id === $shop, // modifiable ici
            'has_access' => $c->access_hash !== null,
            'access_blocked' => $c->access_hash !== null && $c->pin_failures >= Courier::MAX_PIN_FAILURES,
            'last_seen_at' => $c->last_seen_at,
            'ongoing' => $s['ongoing'] ?? 0, 'delivered' => $s['delivered'] ?? 0, 'failed' => $s['failed'] ?? 0,
            'delivered_month' => $s['delivered_month'] ?? 0,
            'cash_to_remit' => $s['cash_to_remit'] ?? 0, 'cash_count' => $s['cash_count'] ?? 0,
            // À payer au transporteur ce mois-ci : son tarif par course × courses livrées.
            'due_month' => $c->fee_per_delivery ? $c->fee_per_delivery * ($s['delivered_month'] ?? 0) : null,
        ];
    }

    /** Chiffres par transporteur, limités aux commandes visibles (sa pharmacie, ou toutes). */
    private function courierStats(?int $shop, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $out = [];
        $orders = Deliveries::query($shop)->whereIn('courier_id', $ids)->with('items')->get();
        foreach ($orders->groupBy('courier_id') as $id => $list) {
            $cash = $list->filter(fn ($o) => $this->owesCash($o));
            $out[$id] = [
                'ongoing' => $list->whereIn('delivery_status', ['assigned', 'on_the_way'])->count(),
                'delivered' => $list->where('delivery_status', 'delivered')->count(),
                'failed' => (int) $list->sum('delivery_attempts'),
                'delivered_month' => $list->where('delivery_status', 'delivered')->filter(fn ($o) => $o->delivered_at && $o->delivered_at >= now()->startOfMonth())->count(),
                'cash_to_remit' => (int) $cash->sum(fn ($o) => $this->orderCash($o)),
                'cash_count' => $cash->count(),
            ];
        }

        return $out;
    }

    private function cashToRemit(?int $shop)
    {
        return Deliveries::query($shop)->where('delivery_status', 'delivered')->where('payment_method', 'cash_on_delivery')->whereNull('cash_remitted_at');
    }

    private function owesCash(Order $o): bool
    {
        return $o->delivery_status === 'delivered' && $o->payment_method === 'cash_on_delivery' && $o->cash_remitted_at === null;
    }

    /** Argent encaissé par le livreur : les articles + les frais de livraison. */
    private function orderCash(Order $o): int
    {
        return (int) round($o->items->sum(fn ($i) => (float) $i->price * $i->quantity)) + (int) $o->delivery_fee;
    }

    private function courierRules(): array
    {
        return [
            'kind' => ['nullable', Rule::in(array_keys(Courier::KINDS))],
            'name' => ['required', 'string', 'max:120'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9 +]+$/'],
            'vehicle' => ['nullable', Rule::in(array_keys(Courier::VEHICLES))],
            'plate_number' => ['nullable', 'string', 'max:30'],
            'id_number' => ['nullable', 'string', 'max:60'],
            'zone' => ['nullable', 'string', 'max:150'],
            'fee_per_delivery' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** PharmaConnect : ses livreurs ; une officine : les siens et ceux de PharmaConnect. */
    protected function couriersQuery(?int $shop)
    {
        return Courier::query()->when($shop, fn ($q) => $q->where(fn ($w) => $w->where('shop_id', $shop)->orWhereNull('shop_id')), fn ($q) => $q->whereNull('shop_id'));
    }

    protected function find(Request $request): Order
    {
        // Paramètres lus sur la route : le même code sert sous /officine/{shop}/…
        $order = Order::findOrFail((int) $request->route('order'));
        $shop = $this->scope($request);
        abort_unless($order->order_type === 'delivery' && $order->delivery_status !== null, 404);
        if ($shop !== null) {
            abort_unless(in_array($shop, Deliveries::shopIds($order), true), 404);
            abort_if(count(Deliveries::shopIds($order)) > 1, 422, 'Commande partagée avec d’autres pharmacies : sa livraison est organisée par PharmaConnect.');
        }

        return $order->load('courier');
    }
}
