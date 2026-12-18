<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\RingoverCall;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffUser;
use App\Models\Order;
use App\Models\Shop;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\CallLog;
use App\Services\Crm;
use App\Services\Pbx;
use App\Services\Ringover;
use App\Services\SupportDesk;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Téléphonie (Ringover, standard téléphonique ou téléphone de l'appareil) : journal des appels, appel entrant, compte rendu, suivi et configuration. */
class CallController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'direction' => ['nullable', Rule::in(['inbound', 'outbound'])],
            'status' => ['nullable', Rule::in([...array_keys(RingoverCall::STATUSES), 'to_call_back'])],
            'staff' => ['nullable', 'integer'],
            'account' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';
        $phone = PhoneNumber::normalize($v['q'] ?? null);
        $visible = fn () => RingoverCall::visibleTo($request->user());
        $page = $visible()->with(['staff:id,name', 'account:id,owner_id'])
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('contact_label', 'like', $like)->orWhere('contact_number', 'like', $like)->when($phone, fn ($p) => $p->orWhere('contact_number', $phone))))
            ->when($v['direction'] ?? null, fn ($q, $d) => $q->where('direction', $d))
            ->when($v['status'] ?? null, fn ($q, $s) => $s === 'to_call_back' ? $q->toCallBack() : $q->where('status', $s))
            ->when($v['staff'] ?? null, fn ($q, $s) => $q->where('staff_user_id', $s))
            ->when($v['account'] ?? null, fn ($q, $a) => $q->where('crm_account_id', $a))
            ->latest('started_at')->latest('id')->paginate($v['per_page'] ?? 25);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($c) => $this->row($c, $request->user())),
            'to_call_back' => $visible()->toCallBack()->count(),
            'can_dial' => $this->canDial($request->user()),
            'dial_mode' => $this->dialMode($request->user()),
        ]);
    }

    /** Appels en cours pour moi : interrogé régulièrement par le back-office (fiche de l'appelant). */
    public function live(Request $request): JsonResponse
    {
        $me = $request->user();
        $enabled = Ringover::listening() || Pbx::listening() || app()->isLocal()
            || RingoverCall::where('source', 'phone')->where('staff_user_id', $me->id)->whereNull('ended_at')->exists();
        $calls = !$enabled ? collect() : RingoverCall::with(['staff:id,name', 'account:id,owner_id'])
            // Le poste qui sonne, ou le standard tant que personne n'a décroché.
            ->where(fn ($q) => $q->where('staff_user_id', $request->user()->id)->orWhere(fn ($w) => $w->whereNull('staff_user_id')->where('status', 'ringing')))
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('status', 'ringing')->where('started_at', '>', now()->subMinutes(2)))
                ->orWhere(fn ($w) => $w->where('status', 'answered')->where('started_at', '>', now()->subHours(3)))
                // Reste affiché un moment pour écrire le compte rendu.
                ->orWhere(fn ($w) => $w->where('status', 'completed')->whereNull('report')->where('ended_at', '>', now()->subMinutes(5))))
            ->latest('started_at')->limit(6)->get()
            // Plusieurs clics sur « Appeler » : seul le dernier appel du téléphone reste affiché.
            ->unique(fn ($c) => $c->source === 'phone' ? 'phone' : "c{$c->id}")->take(3)->values();

        return response()->json(['enabled' => $enabled, 'can_dial' => $this->canDial($me), 'dial_mode' => $this->dialMode($me), 'calls' => $calls->map(fn ($c) => $this->row($c, $request->user()))]);
    }

    public function show(Request $request, int $call): JsonResponse
    {
        $c = $this->find($request, $call);
        $me = $request->user();
        $account = $c->crm_account_id && $me->hasPermission('crm.view') ? CrmAccount::visibleTo($me)->with('owner:id,name')->find($c->crm_account_id) : null;
        $tickets = $me->hasPermission('support.view') && ($c->shop_id || $c->user_id)
            ? SupportTicket::where($c->shop_id ? 'shop_id' : 'user_id', $c->shop_id ?? $c->user_id)->latest()->limit(5)->get(['id', 'reference', 'subject', 'status', 'created_at']) : [];

        return response()->json([
            'call' => [...$this->row($c, $me), ...$c->only(['from_number', 'to_number', 'answered_at', 'ended_at', 'missed_reason', 'ticket_id'])],
            'account' => $account ? [...$account->only(['id', 'name', 'stage', 'contact_name', 'city', 'last_contact_at']), 'owner' => $account->owner?->name] : null,
            'shop' => $c->shop_id && $me->hasPermission('pharmacies.view') ? Shop::find($c->shop_id)?->only(['id', 'name', 'account_status']) : null,
            'client' => $c->user_id && $me->hasPermission('users.view') ? [
                ...(User::find($c->user_id)?->only(['id', 'name']) ?? []),
                'orders' => $me->hasPermission('orders.view') ? Order::where('user_id', $c->user_id)->latest()->limit(5)->get(['id', 'tracking_number', 'status', 'created_at']) : [],
            ] : null,
            'tickets' => $tickets,
            'previous' => $c->contact_number ? RingoverCall::visibleTo($me)->with(['staff:id,name', 'account:id,owner_id'])->where('contact_number', $c->contact_number)->whereKeyNot($c->id)->latest('started_at')->limit(8)->get()->map(fn ($x) => $this->row($x, $me)) : [],
        ]);
    }

    /**
     * Appel en un clic, vers une fiche ou un numéro saisi : par Ringover ou le standard si la ligne
     * du collaborateur est reliée, sinon avec le téléphone de l'appareil (l'appel est noté pour le compte rendu).
     */
    public function dial(Request $request): JsonResponse
    {
        $data = $request->validate(['number' => ['required', 'string', 'max:30']]);
        $number = PhoneNumber::normalize($data['number']);
        abort_unless($number, 422, 'Numéro invalide. Ajoutez l’indicatif du pays (ex. +242 06 123 45 67).');
        $me = $request->user();
        $mode = $this->dialMode($me);
        $call = match ($mode) {
            'ringover' => ($id = Ringover::dial($me, $number)) ? CallLog::dialed($id, $me, $number) : null,
            'pbx' => Pbx::dial($me, $number),
            default => CallLog::phoned($me, $number),
        };
        StaffAuditLog::record('call.dialed', $call, null, ['numéro' => PhoneNumber::display($number)], null, $call?->contact_label ?? PhoneNumber::display($number));

        return response()->json([
            'message' => $mode === 'phone' ? null : 'Votre poste va sonner : décrochez pour joindre le contact.',
            'call_id' => $call?->id, 'mode' => $mode,
        ], 201);
    }

    /** Compte rendu de l'appel et prochaine relance ; l'historique de la fiche est mis à jour. */
    public function report(Request $request, int $call): JsonResponse
    {
        $c = $this->findMine($request, $call);
        $data = $request->validate([
            'report' => ['nullable', 'required_without:outcome', 'string', 'max:5000'],
            'outcome' => ['nullable', Rule::in(array_keys(CrmActivity::OUTCOMES))],
            ...CrmController::nextRules(),
        ], CrmController::nextMessages() + ['report.required_without' => 'Écrivez un compte rendu ou choisissez un résultat.']);
        $me = $request->user();
        abort_if(!empty($data['next']) && !$c->account, 422, 'Rattachez l’appel à une fiche pour programmer une relance.');

        $c->update(['report' => $data['report'] ?? null, 'outcome' => $data['outcome'] ?? null, 'handled_at' => $c->handled_at ?? now(), 'handled_by' => $c->handled_by ?? $me->id]);
        CallLog::hangUpPhoned($c, $c->outcome);
        if ($c->account) {
            CrmActivity::updateOrCreate(['call_id' => $c->id], ['crm_account_id' => $c->crm_account_id, 'type' => 'appel', 'body' => $c->report, 'outcome' => $c->outcome,
                'staff_user_id' => $me->id, 'staff_name' => $me->name, 'occurred_at' => $c->started_at ?? now()]);
            CrmController::scheduleNext($c->account, $data, $me);
        }

        return response()->json(['message' => 'Compte rendu enregistré.']);
    }

    /** Rattacher un numéro inconnu à une fiche : tous ses appels suivent. */
    public function link(Request $request, int $call): JsonResponse
    {
        $c = $this->findMine($request, $call);
        $data = $request->validate(['account_id' => ['required', 'integer']]);
        $a = CrmAccount::visibleTo($request->user())->findOrFail($data['account_id']);
        if ($c->contact_number && !in_array($c->contact_number, [$a->phone_e164, $a->phone2_e164], true)) {
            $field = !$a->phone ? 'phone' : (!$a->phone2 ? 'phone2' : null);
            $field && $a->update([$field => PhoneNumber::display($c->contact_number)]);
        }
        $c->update(['crm_account_id' => $a->id, 'shop_id' => $a->shop_id, 'contact_label' => $a->name]);
        if ($c->ended_at) {
            CrmActivity::updateOrCreate(['call_id' => $c->id], ['crm_account_id' => $a->id, 'type' => 'appel', 'body' => $c->report, 'outcome' => $c->outcome,
                'staff_user_id' => $c->staff_user_id, 'staff_name' => $c->staff?->name, 'occurred_at' => $c->started_at]);
            $c->status === 'completed' && Crm::contacted($a, $c->outcome, $c->started_at);
        }
        Crm::claimCalls($a);

        return response()->json(['message' => "Appel rattaché à {$a->name}."]);
    }

    /** Appel manqué traité (rappelé autrement, erreur, démarchage…). */
    public function handled(Request $request, int $call): JsonResponse
    {
        $this->findMine($request, $call)->update(['handled_at' => now(), 'handled_by' => $request->user()->id]);

        return response()->json(['message' => 'Appel marqué comme traité.']);
    }

    /** Transformer l'appel en demande d'assistance, suivie dans le module Support. */
    public function ticket(Request $request, int $call): JsonResponse
    {
        $c = $this->findMine($request, $call);
        abort_if($c->ticket_id, 422, 'Une demande existe déjà pour cet appel.');
        $data = $request->validate(SupportDesk::createRules());
        $user = $c->user_id ? User::find($c->user_id) : null;
        $ticket = SupportDesk::open($data, [
            'shop_id' => $c->shop_id, 'user_id' => $user?->id, 'requester_email' => $user?->email,
            'requester_name' => ($c->contact_label ?? PhoneNumber::display($c->contact_number) ?? 'Numéro masqué') . ' (par téléphone)',
        ]);
        $c->update(['ticket_id' => $ticket->id, 'handled_at' => $c->handled_at ?? now(), 'handled_by' => $c->handled_by ?? $request->user()->id]);
        StaffAuditLog::record('call.ticket_created', $ticket, null, null, null, "{$ticket->reference} · {$ticket->subject}");

        return response()->json(['message' => "Demande {$ticket->reference} créée.", 'ticket_id' => $ticket->id], 201);
    }

    /* ---------- Configuration ---------- */

    public function configuration(): JsonResponse
    {
        return response()->json([
            'pbx_token' => Pbx::listening(),
            'pbx_dial' => Pbx::canDial(),
            'pbx_url' => url('/api/backoffice/webhooks/pbx'),
            'api_key' => Ringover::configured(),
            'webhook_key' => Ringover::listening(),
            'webhook_url' => config('services.ringover.webhook_url') ?: null,
            'last_call_at' => RingoverCall::max('created_at'),
            'staff' => $this->callers()->map(fn ($s) => $s->only(['id', 'name', 'email', 'ringover_user_id', 'ringover_number', 'phone_extension']))->values(),
        ]);
    }

    /** Relie les comptes de l'équipe aux utilisateurs Ringover qui ont la même adresse e-mail. */
    public function syncUsers(): JsonResponse
    {
        $remote = collect(Ringover::users())->keyBy('email');
        $n = 0;
        foreach ($this->callers() as $s) {
            $u = $remote->get(mb_strtolower($s->email));
            if ($u && StaffUser::where('ringover_user_id', $u['id'])->whereKeyNot($s->id)->doesntExist()) {
                $s->update(['ringover_user_id' => $u['id'], 'ringover_number' => $u['number'] ?? $s->ringover_number]);
                $n++;
            }
        }
        StaffAuditLog::record('telephony.users_synced', null, null, ['comptes reliés' => $n]);

        return response()->json(['message' => "{$n} compte(s) relié(s) sur {$remote->count()} utilisateur(s) Ringover."]);
    }

    public function updateUser(Request $request, StaffUser $staff): JsonResponse
    {
        $data = $request->validate([
            'ringover_user_id' => ['nullable', 'integer', 'min:1', Rule::unique('backoffice.staff_users', 'ringover_user_id')->ignore($staff->id)],
            'ringover_number' => ['nullable', 'string', 'max:30'],
            'phone_extension' => ['nullable', 'string', 'max:20', 'regex:/^[\w.*#-]+$/', Rule::unique('backoffice.staff_users', 'phone_extension')->ignore($staff->id)],
        ], ['ringover_user_id.unique' => 'Cet utilisateur Ringover est déjà relié à un autre compte.', 'phone_extension.unique' => 'Ce poste est déjà attribué à un autre collaborateur.', 'phone_extension.regex' => 'Poste invalide.']);
        $number = PhoneNumber::normalize($data['ringover_number'] ?? null);
        abort_if(filled($data['ringover_number'] ?? null) && !$number, 422, 'Numéro invalide. Ajoutez l’indicatif du pays.');
        $old = $staff->only(['ringover_user_id', 'ringover_number', 'phone_extension']);
        $staff->update(['ringover_user_id' => $data['ringover_user_id'] ?? null, 'ringover_number' => $number, 'phone_extension' => $data['phone_extension'] ?? null]);
        StaffAuditLog::record('telephony.user_updated', $staff, $old, $staff->only(array_keys($old)));

        return response()->json(['message' => 'Ligne enregistrée.']);
    }

    /* ---------- Outils ---------- */

    private function callers()
    {
        return StaffUser::where('active', true)->whereNotNull('role_id')->with('role')->orderBy('name')->get()->filter(fn ($s) => $s->hasPermission('calls.use'));
    }

    /** Le téléphone de l'appareil reste toujours possible : l'appel est alors noté dans le journal. */
    private function canDial(StaffUser $me): bool
    {
        return $me->hasPermission('calls.use');
    }

    /** ringover ou pbx : le poste du collaborateur sonne ; phone : il compose depuis son téléphone. */
    private function dialMode(StaffUser $me): string
    {
        return match (true) {
            Ringover::configured() && filled($me->ringover_number) => 'ringover',
            Pbx::canDial() && filled($me->phone_extension) => 'pbx',
            default => 'phone',
        };
    }

    private function find(Request $request, int $id): RingoverCall
    {
        // Le standard qui sonne est visible de tous ceux qui téléphonent.
        $c = RingoverCall::with(['staff:id,name', 'account'])->findOrFail($id);
        abort_unless(($c->status === 'ringing' && !$c->staff_user_id) || RingoverCall::visibleTo($request->user())->whereKey($id)->exists(), 404);

        return $c;
    }

    private function findMine(Request $request, int $id): RingoverCall
    {
        $c = $this->find($request, $id);
        abort_if(in_array($c->status, ['ringing'], true) && $c->direction === 'inbound', 422, 'L’appel sonne encore.');

        return $c;
    }

    private function row(RingoverCall $c, StaffUser $me): array
    {
        return [
            ...$c->only(['id', 'source', 'direction', 'status', 'contact_number', 'contact_label', 'shop_id', 'user_id', 'started_at', 'duration', 'report', 'outcome', 'handled_at']),
            // La fiche n'est ouvrable que par son commercial ou un superviseur.
            'crm_account_id' => $c->account && $me->hasPermission('crm.view') && ($c->account->owner_id === $me->id || $me->hasPermission('crm.supervise')) ? $c->crm_account_id : null,
            'contact_display' => PhoneNumber::display($c->contact_number),
            'staff' => $c->staff?->name,
        ];
    }
}
