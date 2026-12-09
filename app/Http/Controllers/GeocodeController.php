<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recherche d'adresse (OpenStreetMap / Nominatim, gratuit, sans clé) pour que le pharmacien
 * place sa pharmacie. Passe par le serveur pour respecter les règles de Nominatim :
 * application identifiée, résultats mis en cache, appels limités (throttle sur la route).
 */
class GeocodeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $q = trim($request->validate(['q' => ['required', 'string', 'min:3', 'max:200']])['q']);

        $results = Cache::remember('geocode:' . md5(Str::lower($q)), now()->addDays(7), function () use ($q) {
            try {
                $res = Http::timeout(8)
                    ->withHeaders(['User-Agent' => 'PharmaConnect/1.0 (' . config('app.url') . ')', 'Accept-Language' => 'fr'])
                    ->get('https://nominatim.openstreetmap.org/search', [
                        'q' => $q,
                        'format' => 'jsonv2',
                        'countrycodes' => 'cg',
                        'limit' => 5,
                    ]);
            } catch (Throwable) {
                return null;
            }

            return $res->successful()
                ? collect($res->json())->map(fn ($r) => [
                    'label' => $r['display_name'] ?? '',
                    'latitude' => (float) $r['lat'],
                    'longitude' => (float) $r['lon'],
                ])->values()->all()
                : null;
        });

        if ($results === null) {
            Cache::forget('geocode:' . md5(Str::lower($q))); // ne pas garder une panne en cache

            return response()->json(['message' => 'La recherche d’adresse est momentanément indisponible. Placez le repère à la main.'], 503);
        }

        return response()->json($results);
    }
}
