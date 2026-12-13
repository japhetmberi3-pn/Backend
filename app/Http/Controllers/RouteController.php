<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Itinéraire jusqu'à une pharmacie (service de routage d'OpenStreetMap, gratuit, sans clé :
 * le même que celui d'openstreetmap.org). Passe par le serveur : application identifiée,
 * résultats en cache quelques minutes, appels limités (throttle sur la route).
 */
class RouteController extends Controller
{
    private const PROFILES = ['car' => 'routed-car/route/v1/driving', 'foot' => 'routed-foot/route/v1/foot'];

    public function __invoke(Request $request): JsonResponse
    {
        $v = $request->validate([
            'from_lat' => ['required', 'numeric', 'between:-90,90'],
            'from_lng' => ['required', 'numeric', 'between:-180,180'],
            'to_lat' => ['required', 'numeric', 'between:-90,90'],
            'to_lng' => ['required', 'numeric', 'between:-180,180'],
            'mode' => ['nullable', 'in:car,foot'],
        ]);
        $mode = $v['mode'] ?? 'car';
        // ~10 m de précision : deux demandes très proches partagent le même résultat.
        $coords = sprintf('%.4f,%.4f;%.4f,%.4f', $v['from_lng'], $v['from_lat'], $v['to_lng'], $v['to_lat']);
        $key = "route:{$mode}:{$coords}";

        $route = Cache::remember($key, now()->addMinutes(10), function () use ($mode, $coords) {
            try {
                $res = Http::timeout(10)
                    ->withHeaders(['User-Agent' => 'PharmaConnect/1.0 (' . config('app.url') . ')'])
                    ->get('https://routing.openstreetmap.de/' . self::PROFILES[$mode] . '/' . $coords, [
                        'overview' => 'full',
                        'geometries' => 'geojson',
                        'steps' => 'true',
                    ]);
            } catch (Throwable) {
                return null;
            }
            $code = $res->json('code');
            // « NoRoute » / « NoSegment » (parfois en HTTP 400) : pas de chemin, ce n'est pas une panne.
            if (in_array($code, ['NoRoute', 'NoSegment'], true)) {
                return false;
            }
            $r = $code === 'Ok' ? $res->json('routes.0') : null;
            if (!$r) {
                return null;
            }

            return [
                'distance' => round($r['distance']),
                'duration' => round($r['duration']),
                // [lat, lng] pour Leaflet (le service renvoie [lng, lat]).
                'path' => collect($r['geometry']['coordinates'])->map(fn ($c) => [round($c[1], 6), round($c[0], 6)])->all(),
                'steps' => collect($r['legs'][0]['steps'] ?? [])->map(fn ($s) => [
                    'type' => $s['maneuver']['type'] ?? null,
                    'modifier' => $s['maneuver']['modifier'] ?? null,
                    'exit' => $s['maneuver']['exit'] ?? null,
                    'name' => $s['name'] ?? '',
                    'distance' => round($s['distance']),
                    'location' => [round($s['maneuver']['location'][1], 6), round($s['maneuver']['location'][0], 6)],
                ])->values()->all(),
            ];
        });

        if ($route === null) {
            Cache::forget($key); // ne pas garder une panne en cache

            return response()->json(['message' => 'Le calcul d’itinéraire est momentanément indisponible. Utilisez « Ouvrir dans Google Maps ».'], 503);
        }
        if ($route === false) {
            return response()->json(['message' => 'Aucun itinéraire trouvé entre votre position et la ' . \App\Support\AppContext::shopNoun() . '.'], 422);
        }

        return response()->json([...$route, 'mode' => $mode]);
    }
}
