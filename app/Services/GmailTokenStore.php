<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Conserve le compte Gmail expéditeur (refresh token chiffré)
 * et fournit des access tokens valides pour l'API Gmail.
 */
class GmailTokenStore
{
    private const CACHE_KEY = 'gmail-sender-access-token';

    /** Un fichier par application (ShopX / PharmaConnect) : chacune a son Gmail expéditeur. */
    private static function file(): string
    {
        return config('services.google.gmail_token_file', 'gmail-sender.json');
    }

    public function save(string $email, string $refreshToken): void
    {
        Storage::disk('local')->put(self::file(), Crypt::encryptString(json_encode([
            'email' => $email,
            'refresh_token' => $refreshToken,
        ])));

        Cache::forget(self::CACHE_KEY);
    }

    public function forget(): void
    {
        Storage::disk('local')->delete(self::file());
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array{email: string, refresh_token: string}|null */
    public function get(): ?array
    {
        if (!Storage::disk('local')->exists(self::file())) {
            return null;
        }

        try {
            return json_decode(
                Crypt::decryptString(Storage::disk('local')->get(self::file())),
                true
            );
        } catch (\Throwable) {
            return null;
        }
    }

    public function email(): ?string
    {
        return $this->get()['email'] ?? null;
    }

    public function accessToken(): string
    {
        $cached = Cache::get(self::CACHE_KEY);

        if ($cached) {
            return $cached;
        }

        $sender = $this->get();

        if (!$sender) {
            throw new RuntimeException(
                'Aucun compte Gmail expéditeur connecté (Dashboard Admin > Connecter Gmail).'
            );
        }

        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $sender['refresh_token'],
            'grant_type' => 'refresh_token',
        ]);

        if ($response->failed()) {
            throw new RuntimeException(
                'Impossible de renouveler l\'accès Gmail (' . $response->json('error', $response->status())
                . '). Reconnectez Gmail depuis le Dashboard Admin.'
            );
        }

        $token = (string) $response->json('access_token');
        $ttl = max(60, (int) $response->json('expires_in', 3600) - 120);

        Cache::put(self::CACHE_KEY, $token, $ttl);

        return $token;
    }
}
