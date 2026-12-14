<?php

namespace App\Http\Controllers;

use App\Models\Courier;
use App\Models\Order;
use App\Models\Shop;
use App\Services\Deliveries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Espace livreur (site PharmaConnect, /livreur) : pas de compte ni de mot de passe.
 * Le livreur ouvre le lien personnel reçu de la pharmacie et tape son code PIN ;
 * il voit alors seulement SES courses et peut dire « je pars », « livrée » (avec le code
 * du client) ou « pas pu livrer ». Il ne voit ni les prix d'achat, ni les autres commandes.
 */
class CourierAppController extends Controller
{
    use \App\Http\Controllers\Backoffice\Concerns\ShopDetails;

    private const SESSION_DAYS = 30;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['link' => ['required', 'string', 'min:20', 'max:100'], 'pin' => ['required', 'regex:/^\d{4,6}$/']]);
        $c = Courier::where('access_hash', hash('sha256', $data['link']))->first();
        abort_unless($c && $c->active, 404, 'Ce lien n’est plus valable. Demandez un nouveau lien à la pharmacie.');
        abort_if($c->pin_failures >= Courier::MAX_PIN_FAILURES, 423, 'Trop d’erreurs de code : votre accès est bloqué. Demandez un nouveau lien à la pharmacie.');

        if (! Hash::check($data['pin'], (string) $c->pin_hash)) {
            $c->increment('pin_failures');
            $left = Courier::MAX_PIN_FAILURES - $c->pin_failures;
            abort(422, $left > 0 ? "Code incorrect. Il vous reste {$left} essai" . ($left > 1 ? 's' : '') . '.' : 'Trop d’erreurs de code : votre accès est bloqué. Demandez un nouveau lien à la pharmacie.');
        }

        $token = Str::random(64);
        $c->forceFill(['pin_failures' => 0, 'session_hash' => hash('sha256', $token), 'session_expires_at' => now()->addDays(self::SESSION_DAYS), 'last_seen_at' => now()])->save();

        return response()->json(['token' => $token, 'courier' => ['name' => $c->name]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->courier($request)->forceFill(['session_hash' => null, 'session_expires_at' => null])->save();

        return response()->json(['message' => 'Vous êtes déconnecté.']);
    }

    /** Alertes « Nouvelle course » sur ce téléphone (Web Push). */
    public function subscribePush(Request $request): JsonResponse
    {
        $c = $this->courier($request);
        abort_unless(\App\Services\WebPush::configured(), 503, 'Les notifications ne sont pas encore activées sur le serveur.');
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000', 'url:https'],
            'keys.p256dh' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'keys.auth' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+=*$/'],
        ]);
        abort_if(strlen(\App\Services\WebPush::b64d(rtrim($data['keys']['p256dh'], '='))) !== 65 || strlen(\App\Services\WebPush::b64d(rtrim($data['keys']['auth'], '='))) !== 16, 422, 'Abonnement invalide.');
        \App\Models\CourierPushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            ['courier_id' => $c->id, 'endpoint' => $data['endpoint'], 'p256dh' => rtrim($data['keys']['p256dh'], '='), 'auth' => rtrim($data['keys']['auth'], '=')],
        );

        return response()->json(['message' => 'Vous serez prévenu à chaque nouvelle course.'], 201);
    }

    public function unsubscribePush(Request $request): JsonResponse
    {
        $c = $this->courier($request);
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        \App\Models\CourierPushSubscription::where('courier_id', $c->id)->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();

        return response()->json(['message' => 'Alertes désactivées sur ce téléphone.']);
    }

    /** Mes courses : à faire et en cours, plus celles terminées aujourd'hui. */
    public function me(Request $request): JsonResponse
    {
        $c = $this->courier($request);
        $orders = Order::where('courier_id', $c->id)->where('order_type', 'delivery')
            ->where(fn ($q) => $q->whereIn('delivery_status', ['assigned', 'on_the_way'])
                ->orWhere(fn ($w) => $w->whereIn('delivery_status', ['delivered', 'failed'])->where('updated_at', '>=', now()->startOfDay())))
            ->with('items.product')
            ->orderByRaw("FIELD(delivery_status, 'on_the_way', 'assigned', 'failed', 'delivered')")
            ->orderBy('delivery_date')->orderBy('delivery_time')
            ->limit(50)->get();
        $shops = Shop::whereIn('id', $orders->flatMap(fn ($o) => $o->items->pluck('product.shop_id'))->filter()->unique())->get()->keyBy('id');

        return response()->json([
            'courier' => ['name' => $c->name, 'vehicle' => $c->vehicle],
            'push_key' => \App\Services\WebPush::configured() ? \App\Services\WebPush::publicKey() : null,
            'deliveries' => $orders->map(fn ($o) => $this->row($o, $shops))->values(),
        ]);
    }

    public function depart(Request $request): JsonResponse
    {
        Deliveries::depart($this->myOrder($request), null);

        return response()->json(['message' => 'Bonne route ! Le client est prévenu de votre arrivée.']);
    }

    public function deliver(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'regex:/^\d{4}$/']]);
        // Le livreur doit toujours avoir le code du client : pas de remise « sans code » ici.
        Deliveries::deliver($this->myOrder($request), $data['code'], null, null);

        return response()->json(['message' => 'Livraison confirmée. Merci !']);
    }

    public function fail(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        Deliveries::fail($this->myOrder($request), $data['reason'], null);

        return response()->json(['message' => 'C’est noté : la pharmacie et le client sont prévenus.']);
    }

    /** Livreur connecté (en-tête X-Courier-Token), sinon 401. */
    private function courier(Request $request): Courier
    {
        $token = (string) $request->header('X-Courier-Token');
        $c = strlen($token) === 64 ? Courier::where('session_hash', hash('sha256', $token))->first() : null;
        abort_unless($c && $c->active && $c->access_hash && $c->session_expires_at?->isFuture(), 401, 'Votre session a expiré : rouvrez votre lien et tapez votre code.');
        if (! $c->last_seen_at || $c->last_seen_at->lt(now()->subMinutes(5))) {
            $c->forceFill(['last_seen_at' => now()])->save();
        }
        $request->attributes->set('courier_actor', $c);

        return $c;
    }

    private function myOrder(Request $request): Order
    {
        $c = $this->courier($request);

        return Order::where('order_type', 'delivery')->where('courier_id', $c->id)->findOrFail((int) $request->route('order'));
    }

    private function row(Order $o, $shops): array
    {
        $amount = (int) round($o->items->sum(fn ($i) => (float) $i->price * $i->quantity)) + (int) $o->delivery_fee;
        $cash = $o->payment_method === 'cash_on_delivery' && $o->payment_status !== 'paid';

        return [
            'id' => $o->id,
            'tracking_number' => $o->tracking_number,
            'delivery_status' => $o->delivery_status,
            // La pharmacie a confirmé et préparé : le colis peut partir.
            'ready' => in_array($o->status, ['confirmed', 'preparing', 'shipped'], true),
            'client' => $o->recipient_name ?: 'Client',
            'phone' => $o->phone,
            'address' => $o->address, 'address_details' => $o->address_details, 'neighborhood' => $o->neighborhood, 'city' => $o->city,
            'latitude' => $o->latitude !== null ? (float) $o->latitude : null, 'longitude' => $o->longitude !== null ? (float) $o->longitude : null,
            'delivery_date' => $o->delivery_date?->toDateString(), 'delivery_time' => $o->delivery_time ? substr((string) $o->delivery_time, 0, 5) : null,
            'delivery_note' => $o->delivery_note,
            'items_count' => (int) $o->items->sum('quantity'),
            'to_collect' => $cash ? $amount : 0,
            'failed_reason' => $o->delivery_failed_reason,
            'pickups' => $o->items->pluck('product.shop_id')->filter()->unique()->map(function ($id) use ($shops) {
                $shop = $shops[$id] ?? null;
                $d = $this->details($shop?->description);

                return [
                    'name' => $shop?->name ?? 'Pharmacie',
                    'address' => $d['address'], 'phone' => $d['phone'],
                    'latitude' => $shop?->latitude !== null ? (float) $shop->latitude : null,
                    'longitude' => $shop?->longitude !== null ? (float) $shop->longitude : null,
                ];
            })->values(),
        ];
    }
}
