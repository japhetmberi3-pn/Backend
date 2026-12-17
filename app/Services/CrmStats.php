<?php

namespace App\Services;

use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\CrmFollowup;
use App\Models\Backoffice\RingoverCall;
use App\Models\Backoffice\StaffUser;
use Illuminate\Support\Carbon;

/** Activité commerciale et téléphonique d'une période, pour l'équipe ou pour une seule personne. */
class CrmStats
{
    public static function build(Carbon $from, Carbon $to, ?StaffUser $only = null): array
    {
        $range = [$from, $to];
        $mine = fn ($q, string $col) => $q->when($only, fn ($w) => $w->where($col, $only->id));
        $contacts = fn () => $mine(CrmActivity::whereIn('type', array_diff(array_keys(CrmActivity::TYPES), ['note']))->whereBetween('occurred_at', $range), 'staff_user_id');
        // Passages d'étape de la période, attribués au commercial qui suit la fiche.
        $moves = CrmActivity::with('account:id,owner_id')->where('type', 'etape')->whereBetween('occurred_at', $range)
            ->whereHas('account', fn ($q) => $mine($q, 'owner_id'))->get();
        $reached = fn (string $stage) => $moves->filter(fn ($m) => ($m->meta['to'] ?? null) === $stage)->unique('crm_account_id');
        $won = $reached('actif');
        $lost = $reached('arrete');
        $calls = fn () => $mine(RingoverCall::whereBetween('started_at', $range), 'staff_user_id');

        $stages = $mine(CrmAccount::whereNull('archived_at'), 'owner_id')->selectRaw('stage, COUNT(*) as n')->groupBy('stage')->pluck('n', 'stage');
        $inbound = $calls()->where('direction', 'inbound')->whereNotIn('status', ['ringing', 'answered'])->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $answered = (int) ($inbound['completed'] ?? 0);

        $days = [];
        for ($d = $from->copy(); $d <= $to && count($days) < 367; $d->addDay()) {
            $days[$d->toDateString()] = 0;
        }
        foreach ($contacts()->selectRaw('DATE(occurred_at) as d, COUNT(*) as n')->groupBy('d')->pluck('n', 'd') as $d => $n) {
            $days[$d] = (int) $n;
        }

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'stages' => collect(CrmAccount::STAGES)->map(fn ($label, $s) => ['stage' => $s, 'label' => $label, 'count' => (int) ($stages[$s] ?? 0)])->values(),
            'crm' => [
                'created' => $mine(CrmAccount::whereBetween('created_at', $range)->whereDoesntHave('activities', fn ($q) => $q->where('type', 'creation')->whereNotNull('body')), 'owner_id')->count(),
                'contacts' => $contacts()->count(),
                'won' => $won->count(), 'lost' => $lost->count(),
                'success_rate' => $won->count() + $lost->count() ? round(100 * $won->count() / ($won->count() + $lost->count())) : null,
                'overdue' => $mine(CrmFollowup::where('status', 'pending')->where('due_at', '<', now()), 'assigned_to')->count(),
            ],
            'calls' => [
                'total' => $calls()->count(),
                'outbound' => $calls()->where('direction', 'outbound')->count(),
                'inbound' => $calls()->where('direction', 'inbound')->count(),
                'missed' => (int) $inbound->only(RingoverCall::MISSED)->sum(),
                'answer_rate' => $inbound->sum() ? (int) round(100 * $answered / $inbound->sum()) : null,
                'avg_duration' => (int) round((float) $calls()->where('status', 'completed')->avg('duration')),
            ],
            'per_day' => collect($days)->map(fn ($n, $d) => ['day' => substr($d, 8, 2) . '/' . substr($d, 5, 2), 'contacts' => $n])->values(),
            'staff' => self::perStaff($range, $only, $won, $lost),
        ];
    }

    private static function perStaff(array $range, ?StaffUser $only, $won, $lost): array
    {
        $count = fn ($q, string $col) => $q->whereNotNull($col)->selectRaw("{$col} as k, COUNT(*) as n")->groupBy($col)->pluck('n', 'k');
        $portfolio = $count(CrmAccount::whereNull('archived_at')->whereIn('stage', CrmAccount::OPEN_STAGES), 'owner_id');
        $contacts = $count(CrmActivity::whereIn('type', array_diff(array_keys(CrmActivity::TYPES), ['note']))->whereBetween('occurred_at', $range), 'staff_user_id');
        $done = $count(CrmFollowup::where('status', 'done')->whereBetween('done_at', $range), 'done_by');
        $overdue = $count(CrmFollowup::where('status', 'pending')->where('due_at', '<', now()), 'assigned_to');
        $calls = RingoverCall::whereBetween('started_at', $range)->whereNotNull('staff_user_id')->selectRaw('staff_user_id as k, COUNT(*) as n, COALESCE(SUM(duration), 0) as s')->groupBy('staff_user_id')->get()->keyBy('k');
        $wonBy = $won->countBy(fn ($m) => $m->account->owner_id);
        $lostBy = $lost->countBy(fn ($m) => $m->account->owner_id);

        $owners = CrmAccount::whereNotNull('owner_id')->distinct()->pluck('owner_id');

        return StaffUser::with('role')->orderBy('name')->get()
            ->filter(fn ($s) => $only ? $s->id === $only->id : ($owners->contains($s->id) || $contacts->has($s->id) || $calls->has($s->id)))
            ->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->name, 'portfolio' => (int) ($portfolio[$s->id] ?? 0), 'contacts' => (int) ($contacts[$s->id] ?? 0),
                'won' => (int) ($wonBy[$s->id] ?? 0), 'lost' => (int) ($lostBy[$s->id] ?? 0),
                'followups_done' => (int) ($done[$s->id] ?? 0), 'overdue' => (int) ($overdue[$s->id] ?? 0),
                'calls' => (int) ($calls[$s->id]->n ?? 0), 'call_seconds' => (int) ($calls[$s->id]->s ?? 0),
            ])->values()->all();
    }
}
