<?php

namespace App\Http\Controllers\Backoffice\Concerns;

use App\Models\Shop;

/**
 * La fiche d'une pharmacie range ses coordonnées dans la description
 * (« Adresse : … », « Téléphone : … », « Horaires : … »), comme le front PharmaConnect.
 */
trait ShopDetails
{
    protected function details(?string $description): array
    {
        $fields = [];
        $text = [];

        foreach (preg_split('/\R/u', (string) $description) as $line) {
            if (preg_match('/^\s*([\p{L}\' ]{3,20}?)\s*:\s*(.+)$/u', $line, $m)) {
                $fields[mb_strtolower(trim($m[1]))] = trim($m[2]);
            } elseif (trim($line) !== '') {
                $text[] = trim($line);
            }
        }

        $address = $fields['adresse'] ?? null;
        // « 1 rue Malonga, Bacongo, Brazzaville » : la ville est le dernier élément.
        $parts = $address ? array_map('trim', explode(',', $address)) : [];

        return [
            'address' => $address,
            'city' => count($parts) > 1 ? end($parts) : null,
            'neighborhood' => count($parts) > 2 ? $parts[count($parts) - 2] : null,
            'phone' => $fields['téléphone'] ?? $fields['telephone'] ?? null,
            'hours' => $fields['horaires'] ?? null,
            'about' => implode("\n", $text) ?: null,
        ];
    }

    protected function shopRow(Shop $shop): array
    {
        return [
            'id' => $shop->id,
            'name' => $shop->name,
            'owner' => $shop->user ? ['id' => $shop->user->id, 'name' => $shop->user->name, 'email' => $shop->user->email, 'suspended' => (bool) $shop->user->suspended_at] : null,
            ...$this->details($shop->description),
            'certified_at' => $shop->certified_at,
            'latitude' => $shop->latitude,
            'longitude' => $shop->longitude,
            'verification_status' => $shop->verification_status,
            'verification_note' => $shop->verification_note,
            'verified_at' => $shop->verified_at,
            'verified_by' => $shop->verified_by,
            'account_status' => $shop->account_status,
            'suspension_reason' => $shop->suspension_reason,
            'products_count' => $shop->products_count ?? null,
            'created_at' => $shop->created_at,
        ];
    }
}
