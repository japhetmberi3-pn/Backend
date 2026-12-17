<?php

namespace App\Support;

/**
 * Numéros au format international sans « + » (celui de Ringover), pour comparer un appel à une fiche.
 * Congo-Brazzaville : +242 suivi des 9 chiffres nationaux, zéro compris (06 123 45 67 → 242061234567).
 */
class PhoneNumber
{
    public static function normalize(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        $digits = preg_replace('/\D/', '', $raw);
        $international = str_starts_with($raw, '+');
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $international = true;
        }
        // Numéro national congolais : mobiles 04/05/06…, fixes 22….
        if (!$international && strlen($digits) === 9 && in_array($digits[0], ['0', '2'], true)) {
            return '242' . $digits;
        }
        // « +242 6 123 45 67 » : zéro national oublié.
        if (strlen($digits) === 11 && preg_match('/^242[456]/', $digits)) {
            return '2420' . substr($digits, 3);
        }
        // Sans indicatif reconnaissable, on ne devine pas.
        if ($digits === '' || $digits[0] === '0' || strlen($digits) > 15 || strlen($digits) < ($international ? 8 : 11)) {
            return null;
        }

        return $digits;
    }

    /** Affichage : +242 06 123 45 67. */
    public static function display(?string $e164): ?string
    {
        if (!$e164) {
            return null;
        }

        return preg_match('/^242(\d{2})(\d{3})(\d{2})(\d{2})$/', $e164, $m) ? "+242 {$m[1]} {$m[2]} {$m[3]} {$m[4]}" : '+' . $e164;
    }
}
