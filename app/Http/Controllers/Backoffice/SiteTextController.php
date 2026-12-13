<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Services\SiteTexts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Textes du site PharmaConnect (permission contents.manage). */
class SiteTextController extends Controller
{
    public function show(): JsonResponse
    {
        $overrides = SiteTexts::overrides();

        return response()->json([
            'groups' => collect(SiteTexts::GROUPS)->map(fn ($g, $k) => ['key' => $k, 'title' => $g[0], 'description' => $g[1]])->values(),
            'texts' => collect(SiteTexts::DEFINITIONS)->map(fn ($d, $k) => [
                'key' => $k,
                'group' => $d[0],
                'label' => $d[1],
                'default' => $d[2],
                'max' => $d[3],
                'value' => $overrides[$k] ?? $d[2],
                'modified' => isset($overrides[$k]),
            ])->values(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $rules = ['texts' => ['required', 'array', 'min:1']];
        foreach (SiteTexts::DEFINITIONS as $key => $def) {
            // Clé avec un point : validée telle quelle (pas comme un tableau imbriqué).
            $rules['texts.' . str_replace('.', '\.', $key)] = ['sometimes', 'nullable', 'string', 'max:' . $def[3]];
        }
        $request->validate($rules, [
            'max' => 'Texte trop long : :max caractères au maximum.',
            'string' => 'Ce texte est invalide.',
        ]);
        $values = collect((array) $request->input('texts'))->only(array_keys(SiteTexts::DEFINITIONS));
        abort_if($values->isEmpty(), 422, 'Aucun texte reconnu.');

        $before = SiteTexts::overrides();
        $old = $values->keys()->mapWithKeys(fn ($k) => [$k => $before[$k] ?? SiteTexts::DEFINITIONS[$k][2]])->all();
        SiteTexts::put($values->all(), $request->user()->name);
        $new = $values->keys()->mapWithKeys(fn ($k) => [$k => SiteTexts::get($k)])->all();
        StaffAuditLog::record('texts.updated', null, $old, $new, null, 'Textes du site');

        return response()->json(['message' => 'Textes enregistrés : ils apparaissent tout de suite sur le site.'] + $this->show()->getData(true));
    }
}
