<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Http\Controllers\Backoffice\Concerns\ShopDetails;
use App\Models\Backoffice\StaffAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Informations de l'officine (§3.3) : adresse, téléphone, horaires, présentation et position sur la carte.
 * Le nom (identité administrative) ne change que par MUZAYA.
 */
class SettingsController extends OfficineController
{
    use ShopDetails;

    public function update(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $data = $request->validate([
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[0-9 +().-]*$/'],
            'hours' => ['sometimes', 'nullable', 'string', 'max:150'],
            'about' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'latitude' => ['sometimes', 'nullable', 'required_with:longitude', 'numeric', 'between:-5.2,3.9'],
            'longitude' => ['sometimes', 'nullable', 'required_with:latitude', 'numeric', 'between:11,18.7'],
        ], [
            'latitude.between' => 'La position doit se trouver en République du Congo.',
            'longitude.between' => 'La position doit se trouver en République du Congo.',
        ]);

        $current = $this->details($shop->description);
        $fields = [
            'address' => array_key_exists('address', $data) ? $data['address'] : $current['address'],
            'phone' => array_key_exists('phone', $data) ? $data['phone'] : $current['phone'],
            'hours' => array_key_exists('hours', $data) ? $data['hours'] : $current['hours'],
            'about' => array_key_exists('about', $data) ? $data['about'] : $current['about'],
        ];
        // Même format que le site PharmaConnect : texte libre puis « Clé : valeur ».
        $description = collect([
            trim((string) $fields['about']) ?: null,
            $fields['address'] ? 'Adresse : ' . trim($fields['address']) : null,
            $fields['phone'] ? 'Téléphone : ' . trim($fields['phone']) : null,
            $fields['hours'] ? 'Horaires : ' . trim($fields['hours']) : null,
        ])->filter()->implode("\n");

        $old = $shop->only(['description', 'latitude', 'longitude']);
        $shop->forceFill(['description' => $description ?: null] + collect($data)->only(['latitude', 'longitude'])->all())->save();
        StaffAuditLog::record('officine.settings.updated', $shop, $old, $shop->only(['description', 'latitude', 'longitude']));

        return response()->json(['message' => 'Informations de la pharmacie mises à jour.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }
}
