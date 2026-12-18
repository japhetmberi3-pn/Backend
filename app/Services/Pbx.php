<?php

namespace App\Services;

use App\Models\Backoffice\StaffUser;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Standard téléphonique de l'entreprise (3CX, Yeastar, FreePBX, Asterisk…) relié aux lignes MTN / Airtel.
 * Il nous prévient de chaque appel par une requête simple ; le jeton partagé reste dans .env.
 *
 * Champs acceptés (JSON, formulaire ou paramètres d'adresse) :
 *   event      ringing | answered | ended | missed | voicemail
 *   call_id    identifiant de l'appel sur le standard
 *   direction  in | out
 *   from, to   numéros, au format national (06…) ou international (+242…)
 *   extension  poste du collaborateur qui sonne ou décroche
 *   duration   secondes de conversation (à la fin)
 *   internal   1 pour un appel entre collègues (ignoré)
 */
class Pbx
{
    private const EVENTS = [
        'ringing' => 'ringing', 'ring' => 'ringing', 'start' => 'ringing', 'started' => 'ringing', 'incoming' => 'ringing', 'dialing' => 'ringing',
        'answered' => 'answered', 'answer' => 'answered', 'connected' => 'answered', 'up' => 'answered',
        'ended' => 'hangup', 'end' => 'hangup', 'hangup' => 'hangup', 'completed' => 'hangup', 'bye' => 'hangup',
        'missed' => 'missed', 'noanswer' => 'missed', 'no_answer' => 'missed', 'busy' => 'missed', 'failed' => 'missed', 'cancel' => 'missed',
        'voicemail' => 'voicemail',
    ];

    /** Les événements du standard sont acceptés (jeton renseigné). */
    public static function listening(): bool
    {
        return filled(config('services.pbx.token'));
    }

    /** Le standard sait lancer un appel depuis le back-office. */
    public static function canDial(): bool
    {
        return filled(config('services.pbx.dial_url'));
    }

    public static function verify(Request $request): bool
    {
        $token = (string) config('services.pbx.token');
        $given = $request->header('X-Pbx-Token') ?: $request->bearerToken() ?: $request->query('token');

        return $token !== '' && is_string($given) && hash_equals($token, $given);
    }

    /** Événement reçu du standard. Renvoie faux s'il ne nous concerne pas. */
    public static function handle(array $in): bool
    {
        $event = self::EVENTS[mb_strtolower(trim((string) ($in['event'] ?? $in['status'] ?? '')))] ?? null;
        $id = trim((string) ($in['call_id'] ?? $in['callid'] ?? $in['uniqueid'] ?? ''));
        if (!$event || !preg_match('/^[\w.:@-]{1,70}$/', $id) || filter_var($in['internal'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $outbound = in_array(mb_strtolower((string) ($in['direction'] ?? 'in')), ['out', 'outbound', 'outgoing', 'sortant'], true);
        $extension = trim((string) ($in['extension'] ?? $in['agent'] ?? ''));
        $staff = $extension !== '' ? StaffUser::where('phone_extension', $extension)->value('id') : null;

        return CallLog::record('pbx:' . $id, $event, [
            'source' => 'pbx',
            'direction' => $outbound ? 'outbound' : 'inbound',
            'from_number' => PhoneNumber::normalize((string) ($in['from'] ?? $in['caller'] ?? '')),
            'to_number' => PhoneNumber::normalize((string) ($in['to'] ?? $in['callee'] ?? '')),
            'is_anonymous' => blank($in['from'] ?? $in['caller'] ?? null) && !$outbound,
            'duration_in_seconds' => max(0, (int) ($in['duration'] ?? 0)),
            'staff_user_id' => $staff,
            'reason' => $in['reason'] ?? null,
        ]);
    }

    /** Qui appelle ? Pour afficher le nom sur les postes du standard avant même de décrocher. */
    public static function lookup(?string $raw): array
    {
        $number = PhoneNumber::normalize($raw);
        $found = CallDirectory::identify($number);
        $front = rtrim((string) config('backoffice.frontend_url'), '/');

        return [
            'found' => (bool) $found['contact_label'],
            'name' => $found['contact_label'],
            'number' => PhoneNumber::display($number),
            'url' => $found['crm_account_id'] ? "{$front}/admin/crm/{$found['crm_account_id']}" : null,
        ];
    }

    /** Appel en un clic : le standard fait sonner le poste du collaborateur puis compose le numéro. */
    public static function dial(StaffUser $by, string $number): void
    {
        $national = str_starts_with($number, '242') ? substr($number, 3) : '+' . $number;
        $url = strtr((string) config('services.pbx.dial_url'), [
            '{extension}' => rawurlencode((string) $by->phone_extension), '{number}' => rawurlencode('+' . $number), '{national}' => rawurlencode($national),
        ]);
        $response = rescue(fn () => Http::timeout(10)->send(strtoupper((string) config('services.pbx.dial_method')), $url), null, false);
        abort_unless($response?->successful(), 502, 'Le standard téléphonique n’a pas pu lancer l’appel.');
    }
}
