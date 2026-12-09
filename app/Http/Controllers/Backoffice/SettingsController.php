<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Paramètres de la plateforme (MUZAYA, permission settings.manage). */
class SettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'values' => Settings::all(),
            'groups' => collect(Settings::GROUPS)->map(fn ($g, $k) => ['key' => $k, 'title' => $g[0], 'description' => $g[1]])->values(),
            'definitions' => collect(Settings::DEFINITIONS)->map(fn ($d, $k) => ['key' => $k, 'group' => $d[0], 'label' => $d[1], 'type' => $d[2], 'public' => $d[5], 'help' => $d[6], 'default' => Settings::defaultFor($k)])->values(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $rules = collect(Settings::DEFINITIONS)->mapWithKeys(fn ($d, $k) => [$k => ['sometimes', ...$d[4]]])->all();
        $data = $request->validate($rules);
        $old = collect(Settings::all())->only(array_keys($data))->all();
        Settings::put($data, $request->user()->name);
        // Nouveau seuil de certification : chaque pharmacie est recalculée tout de suite.
        if (array_key_exists('certification_min_products', $data) && (int) $data['certification_min_products'] !== (int) ($old['certification_min_products'] ?? 0)) {
            foreach (\App\Models\Shop::pluck('id') as $id) {
                \App\Services\PharmacyCertification::refresh($id);
            }
        }
        StaffAuditLog::record('settings.updated', null, $old, $data, null, 'Paramètres de la plateforme');

        return response()->json(['message' => 'Paramètres enregistrés.', 'values' => Settings::all()]);
    }
}
