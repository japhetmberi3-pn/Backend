<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    /**
     * Afficher toutes les boutiques.
     */
    /**
     * Pharmacies visibles. Avec ?lat=&lng= (position du visiteur) : distance en km
     * et tri de la plus proche à la plus éloignée (les pharmacies non placées à la fin).
     */
    public function all(Request $request)
    {
        $near = $request->validate([
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
        ]);

        $shops = Shop::publiclyVisible()
            ->with(['products' => fn ($q) => $q->publiclyVisible()])
            ->latest()
            ->get();

        $duty = \App\Models\DutyShift::onDutyShopIds();
        $shops->each(fn (Shop $s) => $s->setAttribute('on_duty', in_array($s->id, $duty, true)));

        if (isset($near['lat'], $near['lng'])) {
            $shops = $shops
                ->each(fn (Shop $s) => $s->setAttribute('distance_km', $s->distanceTo((float) $near['lat'], (float) $near['lng'])))
                ->sortBy(fn (Shop $s) => $s->distance_km ?? INF)
                ->values();
        }

        return response()->json($shops);
    }

    /**
     * Le pharmacien place sa pharmacie sur la carte (zone : République du Congo).
     * Envoyer null pour retirer la position.
     */
    public function updateLocation(Request $request)
    {
        $shop = $request->user()->shop;
        abort_unless($shop, 404, 'Vous n\'avez pas encore de boutique.');

        $data = $request->validate([
            'latitude' => ['present', 'nullable', 'required_with:longitude', 'numeric', 'between:-5.2,3.9'],
            'longitude' => ['present', 'nullable', 'required_with:latitude', 'numeric', 'between:11,18.7'],
        ], [
            'latitude.between' => 'La position doit se trouver en République du Congo.',
            'longitude.between' => 'La position doit se trouver en République du Congo.',
        ]);

        $shop->update($data);

        return response()->json(['message' => $data['latitude'] === null ? 'Position retirée.' : 'Position enregistrée.', 'shop' => $shop]);
    }

    /**
     * Afficher la boutique du vendeur connecté.
     */
    public function index(Request $request)
    {
        $shop = $request->user()
            ->shop()
            ->with('products')
            ->first();

        if (!$shop) {
            return response()->json([
                'message' => 'Vous n\'avez pas encore de boutique.',
            ], 404);
        }

        // Progression vers la certification PharmaConnect (seuil de produits en vente).
        $shop->setAttribute('certification_threshold', \App\Services\PharmacyCertification::threshold());

        return response()->json($shop);
    }

    /**
     * Créer la boutique du vendeur connecté.
     */
    public function store(Request $request)
    {
        // PharmaConnect : une pharmacie n'est créée que par l'équipe PharmaConnect (back-office).
        abort_if(\App\Support\AppContext::isPharma(), 403, 'Les pharmacies sont inscrites par l’équipe PharmaConnect.');

        if ($request->user()->shop) {
            return response()->json([
                'message' => 'Vous avez déjà une boutique.',
            ], 422);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        $shop = Shop::create([
            'user_id' => $request->user()->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
        ]);

        return response()->json([
            'message' => 'Boutique créée avec succès.',
            'shop' => $shop,
        ], 201);
    }

    /** Page publique d'une pharmacie : 404 si elle est suspendue ou refusée par PharmaConnect. */
    public function show(Shop $shop)
    {
        abort_unless(Shop::publiclyVisible()->whereKey($shop->id)->exists(), 404);

        $shop->load(['products' => fn ($q) => $q->publiclyVisible()]);
        $next = \App\Models\DutyShift::visible()->where('shop_id', $shop->id)->where('ends_at', '>', now())->orderBy('starts_at')->first();
        $shop->setAttribute('on_duty', (bool) $next?->starts_at->lte(now()));
        $shop->setAttribute('next_duty', $next ? ['starts_at' => $next->starts_at->toIso8601String(), 'ends_at' => $next->ends_at->toIso8601String(), 'note' => $next->note] : null);

        return response()->json($shop);
    }
}