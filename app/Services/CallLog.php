<?php

namespace App\Services;

use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\RingoverCall;
use App\Models\Backoffice\StaffUser;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Journal des appels, alimenté par les webhooks Ringover (et par la synchronisation horaire).
 * Les événements peuvent arriver deux fois ou dans le désordre : chaque traitement est rejouable.
 */
class CallLog
{
    /** Événement reçu d'un webhook. Renvoie faux s'il ne nous concerne pas. */
    public static function handle(array $event): bool
    {
        $data = (array) ($event['data'] ?? []);
        $name = (string) ($event['event'] ?? '');
        $callId = (string) ($data['call_id'] ?? '');
        if (!preg_match('/^\d{1,30}$/', $callId)) {
            return false;
        }

        return match ($event['resource'] ?? null) {
            'call' => in_array($name, ['ringing', 'answered', 'hangup', 'missed', 'voicemail'], true) && self::apply($callId, $name, $data),
            'aftercall' => self::afterCall($callId, $name, $data),
            default => false,
        };
    }

    private static function apply(string $callId, string $event, array $d): bool
    {
        // Appels entre collègues : sans intérêt commercial.
        if ($d['is_internal'] ?? false) {
            return false;
        }

        [$call, $before] = DB::connection('backoffice')->transaction(function () use ($callId, $event, $d) {
            $inbound = in_array($d['direction'] ?? 'inbound', ['inbound', 'in'], true);
            $call = RingoverCall::createOrFirst(['call_id' => $callId], ['direction' => $inbound ? 'inbound' : 'outbound', 'status' => 'ringing', 'started_at' => self::time($d['start_time'] ?? null) ?? now()]);
            $call = RingoverCall::whereKey($call->id)->lockForUpdate()->first();
            $before = $call->status;

            $call->from_number ??= PhoneNumber::normalize('+' . ($d['from_number'] ?? ''));
            $call->to_number ??= PhoneNumber::normalize('+' . ($d['to_number'] ?? ''));
            if (!$call->contact_number && !($d['is_anonymous'] ?? false)) {
                $call->contact_number = $inbound ? $call->from_number : $call->to_number;
            }
            if (!$call->contact_label) {
                $call->fill(CallDirectory::identify($call->contact_number));
            }
            // Celui qui décroche l'emporte sur celui dont le poste a sonné.
            if (!empty($d['user_id']) && ($event === 'answered' || !$call->ringover_user_id)) {
                $call->ringover_user_id = (int) $d['user_id'];
                $call->staff_user_id = self::staffId((int) $d['user_id'], $d['user']['email'] ?? null) ?? ($event === 'answered' ? null : $call->staff_user_id);
            }

            $ended = self::time($d['hangup_time'] ?? null);
            $seconds = (int) ($d['duration_in_seconds'] ?? 0);
            switch ($event) {
                case 'answered':
                    $call->answered_at ??= self::time($d['answered_time'] ?? null) ?? now();
                    $call->status = $call->ended_at ? 'completed' : 'answered';
                    break;
                case 'hangup':
                    $call->ended_at = $ended ?? now();
                    if ($call->status === 'voicemail') {
                        break;
                    }
                    $done = $call->answered_at || ($seconds > 0 && $call->status !== 'missed');
                    $call->duration = $done ? $seconds : null;
                    $call->status = $done ? 'completed' : ($call->direction === 'inbound' ? 'missed' : 'no_answer');
                    break;
                case 'missed':
                    $call->ended_at ??= $ended ?? now();
                    $call->missed_reason = isset($d['reason']) ? mb_substr((string) $d['reason'], 0, 60) : $call->missed_reason;
                    if (!$call->answered_at && $call->status !== 'voicemail') {
                        $call->status = 'missed';
                    }
                    break;
                case 'voicemail':
                    $call->ended_at ??= $ended ?? now();
                    $call->duration = $seconds ?: $call->duration;
                    $call->status = 'voicemail';
                    break;
            }
            $call->save();

            return [$call, $before];
        });

        if ($call->status !== $before) {
            self::settled($call, $before);
        }

        return true;
    }

    /** Suites d'un appel qui vient de se terminer : historique de la fiche, rappel, notification. */
    private static function settled(RingoverCall $call, string $before): void
    {
        $missed = in_array($call->status, RingoverCall::MISSED, true);
        if (in_array($call->status, ['ringing', 'answered'], true)) {
            return;
        }

        if ($account = $call->account) {
            CrmActivity::updateOrCreate(['call_id' => $call->id], [
                'crm_account_id' => $account->id, 'type' => 'appel', 'staff_user_id' => $call->staff_user_id, 'staff_name' => $call->staff?->name,
                'outcome' => $call->outcome ?? ($call->status === 'no_answer' ? 'sans_reponse' : null), 'occurred_at' => $call->started_at ?? now(),
            ]);
            if ($call->status === 'completed' || $call->status === 'no_answer') {
                Crm::contacted($account, $call->status === 'no_answer' ? 'sans_reponse' : null, $call->started_at ?? now());
            }
        }

        // Le contact a été joint : ses appels manqués précédents ne sont plus à rappeler.
        if ($call->status === 'completed' && $call->contact_number) {
            RingoverCall::toCallBack()->where('contact_number', $call->contact_number)->where('started_at', '<=', $call->started_at)
                ->update(['handled_at' => now(), 'handled_by' => $call->staff_user_id]);
        }

        // Pas d'alerte pour un vieil appel récupéré par la synchronisation.
        if ($missed && !in_array($before, RingoverCall::MISSED, true) && $call->started_at?->gt(now()->subDay())) {
            $who = $call->contact_label ?? PhoneNumber::display($call->contact_number) ?? 'Numéro masqué';
            $title = $call->status === 'voicemail' ? 'Message vocal' : 'Appel manqué';
            $to = $account?->owner_id ?? $call->staff_user_id;
            $to ? StaffNotifier::toStaff($to, 'calls', $title, $who, "/admin/telephonie?appel={$call->id}")
                : StaffNotifier::toPlatform('calls.view_all', 'calls', $title, $who, "/admin/telephonie?appel={$call->id}");
        }
    }

    /** Enregistrement, transcription, résumé : gardés seulement si le paramètre correspondant est activé. */
    private static function afterCall(string $callId, string $event, array $d): bool
    {
        $values = match (true) {
            $event === 'record_available' && Settings::bool('call_recordings_enabled') && Ringover::isRingoverUrl($d['private_record_link'] ?? null) => ['record_url' => $d['private_record_link']],
            $event === 'transcription_available' && Settings::bool('call_transcripts_enabled') && !empty($d['transcription']) => ['transcription' => (string) $d['transcription']],
            $event === 'summary_available' && Settings::bool('call_transcripts_enabled') && !empty($d['summary']) => ['summary' => (string) $d['summary']],
            default => null,
        };

        return $values !== null && RingoverCall::where('call_id', $callId)->update($values) > 0;
    }

    /** Appel lancé depuis le back-office : visible tout de suite, complété ensuite par les webhooks. */
    public static function dialed(string $callId, StaffUser $by, string $number): RingoverCall
    {
        return RingoverCall::updateOrCreate(['call_id' => $callId], [
            'direction' => 'outbound', 'to_number' => $number, 'contact_number' => $number, 'from_number' => $by->ringover_number,
            'staff_user_id' => $by->id, 'ringover_user_id' => $by->ringover_user_id, ...CallDirectory::identify($number),
        ] + (RingoverCall::where('call_id', $callId)->exists() ? [] : ['status' => 'ringing', 'started_at' => now()]));
    }

    /**
     * Ligne de « GET /calls » : rejouée comme une suite d'événements si l'appel manque ou est resté ouvert
     * (webhook perdu, serveur arrêté).
     */
    public static function import(array $row): bool
    {
        $id = (string) ($row['call_id'] ?? '');
        if (!preg_match('/^\d{1,30}$/', $id) || RingoverCall::where('call_id', $id)->whereNotNull('ended_at')->exists()) {
            return false;
        }
        $data = [
            'direction' => $row['direction'] ?? 'in', 'from_number' => $row['from_number'] ?? null, 'to_number' => $row['to_number'] ?? null,
            'start_time' => $row['start_time'] ?? null, 'answered_time' => $row['answered_time'] ?? null, 'hangup_time' => $row['end_time'] ?? null,
            'duration_in_seconds' => $row['incall_duration'] ?? 0, 'user_id' => $row['user']['user_id'] ?? null, 'user' => $row['user'] ?? null,
        ];
        $voicemail = ($row['last_state'] ?? null) === 'VOICEMAIL';
        if (!$voicemail && ($row['is_answered'] ?? false)) {
            self::apply($id, 'answered', $data);
        }

        return self::apply($id, $voicemail ? 'voicemail' : 'hangup', $data);
    }

    private static function staffId(int $ringoverId, ?string $email): ?int
    {
        if ($id = StaffUser::where('ringover_user_id', $ringoverId)->value('id')) {
            return $id;
        }
        // Première fois : rapprochement par l'adresse e-mail, puis mémorisé.
        $staff = $email ? StaffUser::where('email', mb_strtolower($email))->whereNull('ringover_user_id')->first() : null;
        $staff?->forceFill(['ringover_user_id' => $ringoverId])->save();

        return $staff?->id;
    }

    private static function time(mixed $v): ?Carbon
    {
        if (!$v) {
            return null;
        }

        return is_numeric($v) ? Carbon::createFromTimestamp((int) $v, 'UTC') : Carbon::parse((string) $v)->utc();
    }
}
