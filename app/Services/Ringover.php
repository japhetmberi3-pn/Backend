<?php

namespace App\Services;

use App\Models\Backoffice\StaffUser;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Client de l'API publique Ringover (https://developer.ringover.com) et vérification de ses webhooks.
 * La clé d'API et le secret restent dans .env : ils ne sont jamais renvoyés au navigateur.
 */
class Ringover
{
    public static function configured(): bool
    {
        return filled(config('services.ringover.key'));
    }

    /** Les webhooks sont acceptés (clé de signature renseignée). */
    public static function listening(): bool
    {
        return filled(config('services.ringover.webhook_key'));
    }

    /* ---------- Webhooks ---------- */

    /**
     * Signature V3 : Base64(HMAC-SHA256(clé, méthode + URL + corps + horodatage)).
     * Signature V1 : JWT HS512 dont la revendication « payload » est le corps de la requête.
     */
    public static function verify(Request $request): bool
    {
        $key = (string) config('services.ringover.webhook_key');
        if ($key === '') {
            return false;
        }

        $v3 = (string) $request->header('X-Ringover-Webhook-Signature-V3');
        if ($v3 !== '') {
            $time = (string) $request->header('X-Ringover-Request-Signature-V3-Timestamp');
            $url = config('services.ringover.webhook_url') ?: $request->fullUrl();
            $expected = base64_encode(hash_hmac('sha256', $request->method() . $url . $request->getContent() . $time, $key, true));

            return hash_equals($expected, $v3) && abs(time() - (int) $time) <= (int) config('services.ringover.tolerance');
        }

        return self::verifyJwt((string) $request->header('X-Ringover-Webhook-Signature'), $key, $request->getContent());
    }

    private static function verifyJwt(string $jwt, string $key, string $body): bool
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }
        [$head, $claims, $signature] = $parts;
        $decode = fn (string $s) => base64_decode(strtr($s, '-_', '+/'), true);
        $json = fn (string|false $s) => json_decode((string) $s, true, 64, JSON_BIGINT_AS_STRING);

        // L'algorithme est imposé : un jeton « none » ou d'un autre type est refusé.
        if (($json($decode($head))['alg'] ?? null) !== 'HS512'
            || !hash_equals(hash_hmac('sha512', "{$head}.{$claims}", $key, true), (string) $decode($signature))) {
            return false;
        }
        $payload = $json($decode($claims))['payload'] ?? null;
        $payload = is_string($payload) ? $json($payload) : $payload;

        return is_array($payload) && $payload == $json($body);
    }

    /* ---------- API ---------- */

    private static function http(): PendingRequest
    {
        abort_unless(self::configured(), 422, 'Ringover n’est pas encore configuré.');

        // Ringover attend la clé seule, sans « Bearer ».
        return Http::baseUrl((string) config('services.ringover.url'))->withHeaders(['Authorization' => config('services.ringover.key')])
            ->acceptJson()->connectTimeout(5)->timeout(20);
    }

    private static function check(Response $r): Response
    {
        if ($r->failed()) {
            report(new \RuntimeException("Ringover : réponse {$r->status()}"));
            abort(502, match ($r->status()) {
                401, 403 => 'Ringover refuse la clé d’API ou il lui manque un droit (Calls, Users).',
                404 => 'Numéro ou utilisateur inconnu de Ringover.',
                429 => 'Ringover reçoit trop de demandes, réessayez dans un instant.',
                default => 'Ringover ne répond pas correctement, réessayez plus tard.',
            });
        }

        return $r;
    }

    private static function json(Response $r): array
    {
        return (array) json_decode($r->body(), true, 512, JSON_BIGINT_AS_STRING);
    }

    /** Utilisateurs Ringover : [id, nom, e-mail, premier numéro]. */
    public static function users(): array
    {
        return collect(self::json(self::check(self::http()->get('/users')))['list'] ?? [])->map(fn ($u) => [
            'id' => (int) $u['user_id'],
            'name' => trim(($u['firstname'] ?? '') . ' ' . ($u['lastname'] ?? '')),
            'email' => mb_strtolower((string) ($u['email'] ?? '')),
            'number' => isset($u['numbers'][0]['number']) ? (string) $u['numbers'][0]['number'] : null,
        ])->all();
    }

    /**
     * Appel en un clic : Ringover fait sonner le poste du collaborateur, puis appelle le contact.
     * Renvoie l'identifiant de l'appel.
     */
    public static function dial(StaffUser $staff, string $number): ?string
    {
        // Sans son propre numéro, Ringover ferait sonner le propriétaire de la clé d'API.
        abort_unless($staff->ringover_number, 422, 'Votre compte n’est pas encore relié à un numéro Ringover.');

        $response = self::check(self::http()->post('/callback', [
            'from_number' => (int) $staff->ringover_number,
            'to_number' => (int) PhoneNumber::normalize('+' . $number),
            'device' => config('services.ringover.device'),
            'timeout' => 30,
        ]));
        $id = self::json($response)['call_id'] ?? null;

        return $id === null ? null : (string) $id;
    }

    /** Appels terminés d'une période (15 jours au plus). */
    public static function calls(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = [];
        for ($offset = 0; $offset <= 9000; $offset += 500) {
            $r = self::check(self::http()->get('/calls', [
                'start_date' => $from->format('Y-m-d\TH:i:s\Z'), 'end_date' => $to->format('Y-m-d\TH:i:s\Z'),
                'limit_count' => 500, 'limit_offset' => $offset,
            ]));
            $page = self::json($r)['call_list'] ?? [];
            $rows = [...$rows, ...$page];
            if (count($page) < 500) {
                break;
            }
            usleep(600_000); // 2 requêtes par seconde au maximum.
        }

        return $rows;
    }

    /** Adresse d'un fichier Ringover : la clé d'API n'est envoyée à aucun autre domaine. */
    public static function isRingoverUrl(?string $url): bool
    {
        $p = parse_url((string) $url);

        return ($p['scheme'] ?? '') === 'https' && preg_match('/(^|\.)ringover\.com$/i', $p['host'] ?? '') === 1 && !isset($p['user']) && !isset($p['port']);
    }

    public static function download(string $url): Response
    {
        abort_unless(self::isRingoverUrl($url), 404);

        return self::check(Http::withHeaders(['Authorization' => config('services.ringover.key')])->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(60)->get($url));
    }
}
