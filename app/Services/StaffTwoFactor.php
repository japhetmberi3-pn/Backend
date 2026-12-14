<?php

namespace App\Services;

use App\Models\Backoffice\StaffUser;
use App\Support\Totp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Double authentification des comptes du back-office (§17) : application d'authentification (TOTP)
 * et 8 codes de secours à usage unique. Clé et codes chiffrés en base ; codes de secours hachés.
 */
class StaffTwoFactor
{
    public const RECOVERY_CODES = 8;
    private const CHALLENGE_TTL = 300;   // 5 min pour saisir le code après le mot de passe
    private const CHALLENGE_TRIES = 5;

    public static function enabled(StaffUser $user): bool
    {
        return $user->two_factor_confirmed_at !== null && $user->two_factor_secret !== null;
    }

    /** Exigée pour ce compte (réglage « double authentification obligatoire » pour l'équipe PharmaConnect) ? */
    public static function required(StaffUser $user): bool
    {
        return $user->isPlatform() && (bool) Settings::get('backoffice_two_factor_required');
    }

    public static function mustSetUp(StaffUser $user): bool
    {
        return self::required($user) && !self::enabled($user);
    }

    public static function secret(StaffUser $user): ?string
    {
        return $user->two_factor_secret ? Crypt::decryptString($user->two_factor_secret) : null;
    }

    /** Nouvelle clé (non confirmée tant qu'un code n'a pas été saisi). */
    public static function begin(StaffUser $user): string
    {
        $secret = Totp::generateSecret();
        Cache::forget("bo-2fa-last:{$user->id}");
        $user->forceFill(['two_factor_secret' => Crypt::encryptString($secret), 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();

        return $secret;
    }

    /** Codes de secours en clair (affichés une seule fois) ; seuls leurs hachés sont gardés. */
    public static function newRecoveryCodes(StaffUser $user): array
    {
        $codes = collect(range(1, self::RECOVERY_CODES))->map(fn () => Str::lower(Str::random(5) . '-' . Str::random(5)))->all();
        $user->forceFill(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_map(fn ($c) => Hash::make($c), $codes)))])->save();

        return $codes;
    }

    public static function recoveryCodesLeft(StaffUser $user): int
    {
        return $user->two_factor_recovery_codes ? count(json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true) ?: []) : 0;
    }

    /** Code de l'application (refusé s'il a déjà servi) ou code de secours (consommé). */
    public static function check(StaffUser $user, string $code): bool
    {
        $secret = self::secret($user);
        if (!$secret) {
            return false;
        }
        $code = trim($code);

        if (preg_match('/^\d{3}\s?\d{3}$/', $code)) {
            $step = Totp::verify($secret, $code);
            $key = "bo-2fa-last:{$user->id}";
            if ($step === null || $step <= (int) Cache::get($key, 0)) {
                return false;
            }
            Cache::put($key, $step, 120);

            return true;
        }

        $hashes = $user->two_factor_recovery_codes ? json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true) : [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check(Str::lower($code), $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($hashes)))])->save();

                return true;
            }
        }

        return false;
    }

    public static function disable(StaffUser $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    }

    /** Étape « code » de la connexion : jeton temporaire, jamais un accès au back-office. */
    public static function createChallenge(StaffUser $user): string
    {
        $challenge = Str::random(64);
        Cache::put('bo-2fa-challenge:' . hash('sha256', $challenge), ['user' => $user->id, 'tries' => 0], self::CHALLENGE_TTL);

        return $challenge;
    }

    /** Utilisateur du défi s'il est encore valable ; compte les essais (5 au plus). */
    public static function challengeUser(string $challenge): ?StaffUser
    {
        $key = 'bo-2fa-challenge:' . hash('sha256', $challenge);
        $data = Cache::get($key);
        if (!$data || $data['tries'] >= self::CHALLENGE_TRIES) {
            Cache::forget($key);

            return null;
        }
        Cache::put($key, ['user' => $data['user'], 'tries' => $data['tries'] + 1], self::CHALLENGE_TTL);

        return StaffUser::find($data['user']);
    }

    public static function forgetChallenge(string $challenge): void
    {
        Cache::forget('bo-2fa-challenge:' . hash('sha256', $challenge));
    }
}
