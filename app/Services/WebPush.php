<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use App\Support\AppContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Notifications push sur l'appareil (Web Push : RFC 8030, chiffrement RFC 8291 « aes128gcm »,
 * identification VAPID RFC 8292), sans dépendance externe : OpenSSL suffit.
 *
 * Le message est chiffré pour le navigateur : le service push (Google, Mozilla, Apple)
 * le transporte sans pouvoir le lire.
 */
class WebPush
{
    /** En-tête DER d'une clé publique P-256 (SubjectPublicKeyInfo), suivie des 65 octets du point. */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function configured(): bool
    {
        return (bool) config('services.webpush.public_key') && (bool) config('services.webpush.private_key');
    }

    public static function publicKey(): ?string
    {
        return config('services.webpush.public_key') ?: null;
    }

    /**
     * Envoie la notification à tous les appareils de l'utilisateur, après la réponse HTTP
     * (la page n'attend pas les services push). Appareils expirés : supprimés.
     *
     * @param  array{title: string, body: string, url?: string, tag?: string}  $message
     */
    public static function toUser(User $user, array $message): void
    {
        if (!self::configured()) {
            return;
        }
        $context = AppContext::current();
        $userId = $user->id;
        \Illuminate\Support\defer(function () use ($context, $userId, $message) {
            AppContext::use($context);
            foreach (PushSubscription::where('user_id', $userId)->get() as $sub) {
                self::send($sub, $message);
            }
        });
    }

    /** Envoi à un appareil. Renvoie vrai si le service push l'a accepté. */
    public static function send(PushSubscription|\App\Models\Backoffice\StaffPushSubscription|\App\Models\CourierPushSubscription $sub, array $message): bool
    {
        try {
            $payload = json_encode([
                'title' => mb_substr($message['title'], 0, 120),
                'body' => mb_substr($message['body'], 0, 400),
                'url' => self::safeUrl($message['url'] ?? '/notifications'),
                'tag' => $message['tag'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $body = self::encrypt($payload, self::b64d($sub->p256dh), self::b64d($sub->auth));

            $res = Http::timeout(8)->withHeaders([
                'Authorization' => self::vapidHeader($sub->endpoint),
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'TTL' => '86400',
                'Urgency' => 'high',
            ])->withBody($body, 'application/octet-stream')->post($sub->endpoint);

            if (in_array($res->status(), [404, 410], true)) {
                $sub->delete(); // abonnement expiré ou retiré par l'utilisateur
                return false;
            }
            if ($res->successful()) {
                $sub->forceFill(['last_used_at' => now()])->saveQuietly();
                return true;
            }
            Log::warning('Web Push refusé', ['status' => $res->status(), 'subscription' => $sub->id]);
        } catch (Throwable $e) {
            Log::warning('Web Push en échec : ' . $e->getMessage(), ['subscription' => $sub->id]);
        }

        return false;
    }

    /** Seulement une page du site (jamais une autre adresse). */
    public static function safeUrl(mixed $url): string
    {
        return is_string($url) && preg_match('~^/(?![/\\\\])[^\s]*$~', $url) ? $url : '/notifications';
    }

    /* ---------- Chiffrement RFC 8291 ---------- */

    /**
     * @param  string  $uaPublic  clé publique du navigateur (65 octets, point non compressé)
     * @param  string  $authSecret  secret d'authentification du navigateur (16 octets)
     */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?string $salt = null, $serverKey = null): string
    {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) !== 16) {
            throw new RuntimeException('Clés d’abonnement invalides.');
        }
        $serverKey ??= openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $asPublic = self::rawPublicKey($serverKey);
        $shared = openssl_pkey_derive(self::publicKeyPem($uaPublic), $serverKey, 32);
        if ($shared === false) {
            throw new RuntimeException('Échange de clés impossible.');
        }

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
        $salt ??= random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
    }

    /* ---------- VAPID (RFC 8292) ---------- */

    public static function vapidHeader(string $endpoint, ?int $now = null): string
    {
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new RuntimeException('Adresse de service push invalide.');
        }
        $aud = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $header = self::b64e(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64e(json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => config('services.webpush.subject')], JSON_UNESCAPED_SLASHES));
        $signed = $header . '.' . $claims;

        $publicRaw = self::b64d(config('services.webpush.public_key'));
        $private = openssl_pkey_get_private(self::privateKeyPem(self::b64d(config('services.webpush.private_key')), $publicRaw));
        if (!$private || !openssl_sign($signed, $der, $private, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Clé VAPID invalide.');
        }

        return 'vapid t=' . $signed . '.' . self::b64e(self::derToRaw($der)) . ', k=' . config('services.webpush.public_key');
    }

    /** Nouvelle paire de clés VAPID : [publique (65 octets), privée (32 octets)] en base64url. */
    public static function generateVapidKeys(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($key)['ec']['d'];

        return [self::b64e(self::rawPublicKey($key)), self::b64e(str_pad($d, 32, "\0", STR_PAD_LEFT))];
    }

    /* ---------- Outils ---------- */

    public static function rawPublicKey($key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    public static function publicKeyPem(string $raw): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::P256_SPKI_PREFIX) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** ECPrivateKey (RFC 5915) à partir du scalaire privé et de la clé publique. */
    public static function privateKeyPem(string $d, string $publicRaw): string
    {
        $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $publicRaw;

        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    /** Signature ECDSA : DER (OpenSSL) → r||s sur 64 octets (JWT ES256). */
    public static function derToRaw(string $der): string
    {
        $offset = 2;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$offset + 1]);
            $int = ltrim(substr($der, $offset + 2, $len), "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $len;
        }

        return $out;
    }

    public static function b64e(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64d(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
    }
}
