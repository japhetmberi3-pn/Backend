<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\CrmFollowup;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffUser;
use App\Models\Shop;
use App\Models\SupportTicket;
use App\Services\Crm;
use App\Services\CrmImport;
use App\Services\CrmStats;
use App\Services\Settings;
use App\Services\StaffNotifier;
use App\Support\PhoneNumber;
use App\Support\Spreadsheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CRM commercial : prospects, pharmacies partenaires, étapes, échanges et relances.
 * Un commercial n'accède qu'à ses fiches ; « crm.supervise » donne accès à toutes.
 */
class CrmController extends Controller
{
    /** Listes de choix des écrans. */
    public function options(Request $request): JsonResponse
    {
        return response()->json([
            'stages' => CrmAccount::STAGES, 'sources' => CrmAccount::SOURCES,
            'activity_types' => CrmActivity::TYPES, 'outcomes' => CrmActivity::OUTCOMES, 'followup_types' => CrmFollowup::TYPES,
            'staff' => $request->user()->hasPermission('crm.supervise') ? $this->salespeople()->map->only(['id', 'name'])->values() : [],
            'whatsapp_templates' => collect(['presentation' => 'Présentation', 'relance' => 'Relance', 'bienvenue' => 'Bienvenue'])
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'text' => (string) Settings::get("crm_whatsapp_{$key}")])
                ->filter(fn ($t) => $t['text'] !== '')->values(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'stage' => ['nullable', Rule::in(array_keys(CrmAccount::STAGES))],
            'kind' => ['nullable', Rule::in(['prospects', 'partners'])],
            'attention' => ['nullable', Rule::in(['no_response', 'unplanned', 'overdue', 'at_risk'])],
            'owner' => ['nullable', 'string', 'regex:/^(none|\d+)$/'],
            'archived' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $page = $this->filtered($request, $v)->with('owner:id,name')->withMin(['followups as next_followup_at' => fn ($q) => $q->where('status', 'pending')], 'due_at')
            ->latest('updated_at')->latest('id')->paginate($v['per_page'] ?? 25);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($a) => $this->row($a))]);
    }

    /** Tableau des étapes : les fiches les plus récentes de chaque colonne. */
    public function pipeline(Request $request): JsonResponse
    {
        $v = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'owner' => ['nullable', 'string', 'regex:/^(none|\d+)$/']]);
        $counts = $this->filtered($request, $v)->selectRaw('stage, COUNT(*) as n')->groupBy('stage')->pluck('n', 'stage');

        return response()->json(['columns' => collect(CrmAccount::STAGES)->map(fn ($label, $stage) => [
            'stage' => $stage, 'label' => $label, 'count' => (int) ($counts[$stage] ?? 0),
            'accounts' => empty($counts[$stage]) ? [] : $this->filtered($request, $v)->where('stage', $stage)->with('owner:id,name')
                ->withMin(['followups as next_followup_at' => fn ($q) => $q->where('status', 'pending')], 'due_at')
                ->latest('stage_changed_at')->limit(30)->get()->map(fn ($a) => $this->row($a)),
        ])->values()]);
    }

    private function filtered(Request $request, array $v)
    {
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';
        $phone = PhoneNumber::normalize($v['q'] ?? null);

        return CrmAccount::visibleTo($request->user())
            ->when($request->boolean('archived'), fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('contact_name', 'like', $like)->orWhere('city', 'like', $like)
                ->orWhere('phone', 'like', $like)->when($phone, fn ($p) => $p->orWhere('phone_e164', $phone)->orWhere('phone2_e164', $phone))))
            ->when($v['stage'] ?? null, fn ($q, $s) => $q->where('stage', $s))
            ->when(($v['kind'] ?? null) === 'partners', fn ($q) => $q->whereNotNull('shop_id'))
            ->when(($v['kind'] ?? null) === 'prospects', fn ($q) => $q->whereNull('shop_id'))
            ->when($v['owner'] ?? null, fn ($q, $o) => $o === 'none' ? $q->whereNull('owner_id') : $q->where('owner_id', $o))
            ->when($v['attention'] ?? null, fn ($q, $a) => match ($a) {
                'no_response' => $q->where('unanswered_count', '>', 0)->whereIn('stage', CrmAccount::OPEN_STAGES),
                'unplanned' => $q->whereIn('stage', CrmAccount::OPEN_STAGES)->whereDoesntHave('followups', fn ($f) => $f->where('status', 'pending')),
                'overdue' => $q->whereHas('followups', fn ($f) => $f->where('status', 'pending')->where('due_at', '<', now())),
                'at_risk' => $q->whereIn('health', ['en_baisse', 'inactif']),
            });
    }

    public function show(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $a->load('owner:id,name');
        $shop = $a->shop_id ? Shop::find($a->shop_id) : null;
        $me = $request->user();

        return response()->json([
            'account' => [
                ...$this->row($a),
                ...$a->only(['contact_role', 'phone2', 'email', 'address', 'neighborhood', 'source', 'observations', 'closed_reason', 'created_at', 'archived_at']),
                'integrated_at' => $a->integrated_at?->toDateString(),
            ],
            // Activité en direct sur la plateforme (la liste garde le calcul de la nuit).
            'activity' => $a->shop_id ? \App\Services\PartnerHealth::forShop($a->shop_id) : null,
            'shop' => $shop?->only(['id', 'name', 'account_status', 'verification_status']),
            'activities' => $a->activities()->with('call')->latest('occurred_at')->latest('id')->limit(100)->get()->map(fn ($x) => [
                ...$x->only(['id', 'type', 'outcome', 'body', 'meta', 'occurred_at', 'staff_name']),
                'call' => $x->call?->only(['id', 'direction', 'status', 'duration', 'report']),
            ]),
            'followups' => $a->followups()->with('assignee:id,name')->orderByRaw("status = 'pending' DESC")->orderBy('due_at')->limit(50)->get()->map(fn ($f) => $this->followupRow($f)),
            'tickets' => $a->shop_id && $me->hasPermission('support.view')
                ? SupportTicket::where('shop_id', $a->shop_id)->latest()->limit(10)->get(['id', 'reference', 'subject', 'status', 'created_at']) : [],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $me = $request->user();
        $owner = $data['owner_id'] ?? null;
        unset($data['owner_id']);
        $this->guardDuplicate($data, null);

        $a = CrmAccount::create($data + [
            'stage' => 'nouveau', 'stage_changed_at' => now(), 'created_by' => $me->id,
            'owner_id' => $me->hasPermission('crm.supervise') && $owner ? $owner : $me->id,
        ]);
        Crm::log($a, 'creation', null, null, [], $me);
        Crm::claimCalls($a);
        StaffAuditLog::record('crm.created', $a, null, ['étape' => CrmAccount::STAGES['nouveau']]);
        $this->notifyOwner($a, $me);

        return response()->json(['message' => 'Prospect ajouté.', 'account' => $this->row($a->load('owner:id,name'))], 201);
    }

    public function update(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $data = $this->validated($request, true);
        unset($data['owner_id']);
        $this->guardDuplicate($data, $a->id);
        $old = $a->only(array_keys($data));
        $a->update($data);
        Crm::claimCalls($a);
        $changed = array_intersect_key($a->getChanges(), $old);
        if ($changed) {
            StaffAuditLog::record('crm.updated', $a, array_intersect_key($old, $changed), $changed);
        }

        return response()->json(['message' => 'Fiche mise à jour.']);
    }

    public function stage(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $data = $request->validate([
            'stage' => ['required', Rule::in(array_keys(CrmAccount::STAGES))],
            'reason' => ['required_if:stage,arrete', 'nullable', 'string', 'min:3', 'max:500'],
        ], ['reason.required_if' => 'Indiquez pourquoi le partenariat est suspendu ou abandonné.']);
        abort_if($data['stage'] === 'actif' && !$a->shop_id, 422, 'Inscrivez d’abord la pharmacie : sa fiche passera automatiquement en « Partenaire actif ».');

        $from = $a->stage;
        Crm::moveTo($a, $data['stage'], $data['reason'] ?? null, $request->user());
        StaffAuditLog::record('crm.stage_changed', $a, ['étape' => CrmAccount::STAGES[$from]], ['étape' => CrmAccount::STAGES[$a->stage]], $data['reason'] ?? null);

        return response()->json(['message' => 'Étape : ' . CrmAccount::STAGES[$a->stage] . '.']);
    }

    /** Confier la fiche (et ses relances en attente) à un autre commercial. */
    public function assign(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $data = $request->validate(['owner_id' => ['present', 'nullable', 'integer']]);
        $owner = $data['owner_id'] ? $this->salesperson($data['owner_id']) : null;
        $old = $a->owner?->name;
        $a->update(['owner_id' => $owner?->id]);
        $a->followups()->where('status', 'pending')->update(['assigned_to' => $owner?->id, 'reminded_at' => null]);
        Crm::log($a, 'attribution', $owner ? "Fiche confiée à {$owner->name}." : 'Fiche sans responsable.', null, [], $request->user());
        StaffAuditLog::record('crm.assigned', $a, ['commercial' => $old], ['commercial' => $owner?->name]);
        $this->notifyOwner($a, $request->user());

        return response()->json(['message' => $owner ? "Fiche confiée à {$owner->name}." : 'Responsable retiré.']);
    }

    public function archive(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $archived = $request->validate(['archived' => ['required', 'boolean']])['archived'];
        $a->update(['archived_at' => $archived ? now() : null]);
        if ($archived) {
            $a->followups()->where('status', 'pending')->update(['status' => 'cancelled']);
        }
        StaffAuditLog::record($archived ? 'crm.archived' : 'crm.restored', $a);

        return response()->json(['message' => $archived ? 'Fiche archivée.' : 'Fiche restaurée.']);
    }

    /** Compte rendu d'un échange, avec la prochaine relance dans le même geste. */
    public function storeActivity(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CrmActivity::TYPES))],
            'outcome' => ['nullable', Rule::in(array_keys(CrmActivity::OUTCOMES))],
            'body' => ['nullable', 'required_without:outcome', 'string', 'max:5000'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:' . now()->addMinutes(5)->toIso8601String()],
            ...self::nextRules(),
        ], self::nextMessages() + ['body.required_without' => 'Écrivez un compte rendu ou choisissez un résultat.']);

        Crm::log($a, $data['type'], $data['body'] ?? null, $data['type'] === 'note' ? null : ($data['outcome'] ?? null),
            ['occurred_at' => Carbon::parse($data['occurred_at'] ?? now())->utc()], $request->user());
        self::scheduleNext($a, $data, $request->user());

        return response()->json(['message' => 'Échange enregistré.'], 201);
    }

    /**
     * Message WhatsApp ouvert depuis la fiche : noté dans l'historique. Ce n'est pas encore un contact
     * abouti ; la réponse de la pharmacie s'ajoute avec « Nouvel échange » (type WhatsApp).
     */
    public function whatsapp(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $data = $request->validate(['message' => ['nullable', 'string', 'max:2000'], 'number' => ['required', 'string', 'max:30']]);
        $number = PhoneNumber::normalize($data['number']);
        abort_unless($number && in_array($number, [$a->phone_e164, $a->phone2_e164], true), 422, 'Ce numéro n’est pas celui de la fiche.');
        $me = $request->user();
        $a->activities()->create([
            'type' => 'whatsapp', 'body' => $data['message'] ?? null, 'meta' => ['sent' => true, 'to' => $number],
            'staff_user_id' => $me->id, 'staff_name' => $me->name, 'occurred_at' => now(),
        ]);

        return response()->json(['message' => null], 201);
    }

    /* ---------- Relances ---------- */

    public function followups(Request $request): JsonResponse
    {
        $v = $request->validate([
            'scope' => ['nullable', Rule::in(['overdue', 'today', 'upcoming', 'done'])],
            'assigned_to' => ['nullable', 'integer'],
            'day_end' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        // Fin de la journée selon le fuseau du navigateur.
        $end = Carbon::parse($v['day_end'] ?? now()->endOfDay())->utc();
        $base = fn () => CrmFollowup::visibleTo($request->user())->when($v['assigned_to'] ?? null, fn ($q, $s) => $q->where('assigned_to', $s));
        $scoped = fn (string $s) => match ($s) {
            'overdue' => $base()->where('status', 'pending')->where('due_at', '<', now()),
            'today' => $base()->where('status', 'pending')->whereBetween('due_at', [now(), $end]),
            'upcoming' => $base()->where('status', 'pending')->where('due_at', '>', $end),
            'done' => $base()->where('status', 'done'),
        };
        $scope = $v['scope'] ?? 'today';
        $page = $scoped($scope)->with(['account:id,name,phone,phone_e164,city,stage', 'assignee:id,name'])
            ->when($scope === 'done', fn ($q) => $q->latest('done_at'), fn ($q) => $q->orderBy('due_at'))->paginate($v['per_page'] ?? 25);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($f) => [...$this->followupRow($f), 'account' => $f->account->only(['id', 'name', 'phone', 'phone_e164', 'city', 'stage'])]),
            'counts' => collect(['overdue', 'today', 'upcoming'])->mapWithKeys(fn ($s) => [$s => $scoped($s)->count()]),
        ]);
    }

    public function storeFollowup(Request $request, int $account): JsonResponse
    {
        $a = $this->find($request, $account);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CrmFollowup::TYPES))],
            'due_at' => ['required', 'date', 'after:now'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['due_at.after' => 'Choisissez une date à venir.']);
        $data['due_at'] = Carbon::parse($data['due_at'])->utc();
        Crm::schedule($a, $data, $request->user());

        return response()->json(['message' => 'Relance programmée.'], 201);
    }

    /** Reporter ou annuler. */
    public function updateFollowup(Request $request, int $followup): JsonResponse
    {
        $f = $this->findFollowup($request, $followup);
        $data = $request->validate([
            'due_at' => ['required_without:cancel', 'date', 'after:now'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'cancel' => ['sometimes', 'accepted'],
        ], ['due_at.after' => 'Choisissez une date à venir.']);
        if ($data['cancel'] ?? false) {
            $f->update(['status' => 'cancelled']);

            return response()->json(['message' => 'Relance annulée.']);
        }
        $f->update(['due_at' => Carbon::parse($data['due_at'])->utc(), 'reminded_at' => null] + array_intersect_key($data, ['note' => 1]));

        return response()->json(['message' => 'Relance reportée.']);
    }

    /** Relance faite : le résultat rejoint l'historique de la fiche. */
    public function completeFollowup(Request $request, int $followup): JsonResponse
    {
        $f = $this->findFollowup($request, $followup);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(array_keys(CrmActivity::OUTCOMES))],
            'result' => ['nullable', 'string', 'max:1000'],
            ...self::nextRules(),
        ], self::nextMessages() + ['outcome.required' => 'Choisissez le résultat de la relance.']);

        $f->update(['status' => 'done', 'done_at' => now(), 'done_by' => $request->user()->id, 'result' => $data['result'] ?? null]);
        Crm::log($f->account, $f->type, $data['result'] ?? $f->note, $data['outcome'], ['meta' => ['followup_id' => $f->id]], $request->user());
        self::scheduleNext($f->account, $data, $request->user());

        return response()->json(['message' => 'Relance terminée.']);
    }

    /* ---------- Supervision ---------- */

    public function stats(Request $request): JsonResponse
    {
        $v = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $from = Carbon::parse($v['from'] ?? now()->subDays(30))->startOfDay();
        $to = Carbon::parse($v['to'] ?? now())->endOfDay();
        abort_if($from->diffInDays($to) > 366, 422, 'Période trop longue : un an au maximum.');
        $me = $request->user();

        return response()->json(CrmStats::build($from, $to, $me->hasPermission('crm.supervise') ? null : $me));
    }

    public function importShops(Request $request): JsonResponse
    {
        $n = Crm::importShops($request->user());
        StaffAuditLog::record('crm.shops_imported', null, null, ['fiches' => $n]);

        return response()->json(['message' => $n ? "{$n} fiche(s) partenaire(s) créée(s)." : 'Toutes les pharmacies inscrites ont déjà leur fiche.']);
    }

    /* ---------- Import et export ---------- */

    /** Aperçu d'un fichier de pharmacies : rien n'est créé. */
    public function importPreview(Request $request): JsonResponse
    {
        $analysis = $this->analyseFile($request);

        return response()->json([...$analysis, 'rows' => array_slice($analysis['rows'], 0, 300)]);
    }

    /** Crée les fiches nouvelles du fichier (le même que pour l'aperçu). */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'owner_id' => ['nullable', 'integer'],
            'source' => ['nullable', Rule::in(array_keys(CrmAccount::SOURCES))],
        ]);
        $owner = !empty($data['owner_id']) ? $this->salesperson((int) $data['owner_id']) : null;
        $analysis = $this->analyseFile($request);
        abort_unless($analysis['counts']['new'], 422, 'Aucune nouvelle pharmacie dans ce fichier.');
        $n = \Illuminate\Support\Facades\DB::connection('backoffice')->transaction(fn () => CrmImport::apply($analysis, $owner?->id, $data['source'] ?? null, $request->user()));
        StaffAuditLog::record('crm.imported', null, null, ['fiches créées' => $n, 'doublons ignorés' => $analysis['counts']['duplicate'], 'lignes en erreur' => $analysis['counts']['error']]);
        if ($owner && $owner->id !== $request->user()->id) {
            StaffNotifier::toStaff($owner->id, 'crm', 'Nouvelles fiches à suivre', "{$n} pharmacie(s) importée(s)", '/admin/crm?tab=prospects');
        }

        return response()->json(['message' => "{$n} fiche(s) créée(s).", 'created' => $n]);
    }

    /** Portefeuille au format Excel (CSV « ; », UTF-8 avec BOM), avec les filtres de la liste. */
    public function export(Request $request): StreamedResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'stage' => ['nullable', Rule::in(array_keys(CrmAccount::STAGES))],
            'kind' => ['nullable', Rule::in(['prospects', 'partners'])],
            'attention' => ['nullable', Rule::in(['no_response', 'unplanned', 'overdue', 'at_risk'])],
            'owner' => ['nullable', 'string', 'regex:/^(none|\d+)$/'],
            'archived' => ['nullable', 'boolean'],
        ]);
        $query = $this->filtered($request, $v)->with('owner:id,name')->withMin(['followups as next_followup_at' => fn ($q) => $q->where('status', 'pending')], 'due_at')->orderBy('name');
        StaffAuditLog::record('crm.exported', null, null, ['fiches' => (clone $query)->count()]);
        // Numéro congolais au format national (06 123 45 67) : Excel le garde comme du texte.
        $tel = fn (?string $e164, ?string $raw) => $e164 && str_starts_with($e164, '242') ? substr(PhoneNumber::display($e164), 5) : (PhoneNumber::display($e164) ?? $raw);
        $fmt = fn ($d) => $d ? Carbon::parse($d, 'UTC')->timezone('Africa/Brazzaville')->format('d/m/Y') : '';

        return response()->streamDownload(function () use ($query, $fmt, $tel) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Nom', 'Étape', 'Commercial', 'Téléphone', 'Téléphone 2', 'E-mail', 'Contact', 'Fonction', 'Adresse', 'Quartier', 'Ville', 'Origine', 'Dernier contact', 'Prochaine relance', 'Ajoutée le', 'Observations'], ';', '"', '');
            $query->chunk(500, function ($rows) use ($out, $fmt, $tel) {
                foreach ($rows as $a) {
                    // Une cellule qui commence par = + - @ serait lue comme une formule par Excel.
                    $cell = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'{$v}" : $v;
                    fputcsv($out, array_map($cell, [
                        $a->name, CrmAccount::STAGES[$a->stage] ?? $a->stage, $a->owner?->name, $tel($a->phone_e164, $a->phone), $tel($a->phone2_e164, $a->phone2),
                        $a->email, $a->contact_name, $a->contact_role, $a->address, $a->neighborhood, $a->city, CrmAccount::SOURCES[$a->source] ?? '',
                        $fmt($a->last_contact_at), $fmt($a->next_followup_at), $fmt($a->created_at), $a->observations,
                    ]), ';', '"', '');
                }
            });
            fclose($out);
        }, 'crm-pharmacies-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function analyseFile(Request $request): array
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:xlsx,csv,txt']], [
            'file.extensions' => 'Choisissez un fichier Excel (.xlsx) ou CSV.', 'file.max' => 'Fichier trop lourd : 5 Mo au maximum.',
        ]);
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($ext, ['xlsx', 'csv', 'txt'], true), 422, 'Choisissez un fichier Excel (.xlsx) ou CSV. Un ancien fichier .xls doit être réenregistré en .xlsx.');
        try {
            $rows = Spreadsheet::read($file->getRealPath(), $ext, CrmImport::MAX_ROWS + 1);
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        abort_if(count($rows) < 2, 422, 'Le fichier est vide : il faut une ligne de titres puis une ligne par pharmacie.');

        return CrmImport::analyse($rows, $request->user()->hasPermission('crm.supervise'));
    }

    /* ---------- Outils ---------- */

    public static function nextRules(): array
    {
        return [
            'next' => ['nullable', 'array'],
            'next.type' => ['required_with:next', Rule::in(array_keys(CrmFollowup::TYPES))],
            'next.due_at' => ['required_with:next', 'date', 'after:now'],
            'next.note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public static function nextMessages(): array
    {
        return ['next.due_at.after' => 'La prochaine relance doit être à venir.', 'next.due_at.required_with' => 'Choisissez la date de la prochaine relance.'];
    }

    public static function scheduleNext(CrmAccount $a, array $data, StaffUser $by): void
    {
        if (!empty($data['next'])) {
            Crm::schedule($a, ['due_at' => Carbon::parse($data['next']['due_at'])->utc()] + $data['next'], $by);
        }
    }

    private function find(Request $request, int $id): CrmAccount
    {
        return CrmAccount::visibleTo($request->user())->findOrFail($id);
    }

    private function findFollowup(Request $request, int $id): CrmFollowup
    {
        $f = CrmFollowup::visibleTo($request->user())->with('account')->findOrFail($id);
        abort_if($f->status !== 'pending', 422, 'Cette relance est déjà terminée ou annulée.');

        return $f;
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $phone = ['nullable', 'string', 'max:30', 'regex:/^[0-9 +().-]{6,30}$/'];

        return $request->validate([
            'name' => [$partial ? 'sometimes' : 'required', 'required', 'string', 'min:2', 'max:255'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'contact_role' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', ...$phone],
            'phone2' => ['sometimes', ...$phone],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:200'],
            'neighborhood' => ['sometimes', 'nullable', 'string', 'max:100'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'source' => ['sometimes', 'nullable', Rule::in(array_keys(CrmAccount::SOURCES))],
            'observations' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'owner_id' => ['sometimes', 'nullable', 'integer', function ($attr, $value, $fail) {
                if ($value && !$this->salespeople()->contains('id', (int) $value)) {
                    $fail('Cette personne ne peut pas suivre de prospects.');
                }
            }],
        ], ['phone.regex' => 'Numéro de téléphone invalide.', 'phone2.regex' => 'Numéro de téléphone invalide.']);
    }

    /** Deux commerciaux ne démarchent pas la même pharmacie. */
    private function guardDuplicate(array $data, ?int $exceptId): void
    {
        foreach (['phone', 'phone2'] as $field) {
            $e164 = PhoneNumber::normalize($data[$field] ?? null);
            $other = $e164 ? CrmAccount::withPhone($e164)->whereNull('archived_at')->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->with('owner:id,name')->first() : null;
            if ($other) {
                throw ValidationException::withMessages([$field => "Ce numéro est déjà suivi : {$other->name}" . ($other->owner ? " ({$other->owner->name})." : '.')]);
            }
        }
    }

    private function notifyOwner(CrmAccount $a, StaffUser $by): void
    {
        if ($a->owner_id && $a->owner_id !== $by->id) {
            StaffNotifier::toStaff($a->owner_id, 'crm', 'Nouvelle fiche à suivre', $a->name, "/admin/crm/{$a->id}");
        }
    }

    private function salespeople()
    {
        return StaffUser::where('active', true)->whereNotNull('role_id')->with('role')->orderBy('name')->get()->filter(fn ($s) => $s->hasPermission('crm.manage'));
    }

    private function salesperson(int $id): StaffUser
    {
        $s = $this->salespeople()->firstWhere('id', $id);
        abort_unless($s, 422, 'Cette personne ne peut pas suivre de prospects.');

        return $s;
    }

    private function row(CrmAccount $a): array
    {
        return [
            ...$a->only(['id', 'shop_id', 'name', 'stage', 'stage_changed_at', 'contact_name', 'phone', 'phone_e164', 'city', 'last_contact_at', 'unanswered_count', 'health', 'activity_at']),
            'owner' => $a->owner?->only(['id', 'name']),
            'next_followup_at' => $a->next_followup_at ? Carbon::parse($a->next_followup_at, 'UTC') : null,
        ];
    }

    private function followupRow(CrmFollowup $f): array
    {
        return [...$f->only(['id', 'type', 'due_at', 'note', 'status', 'done_at', 'result']), 'assignee' => $f->assignee?->only(['id', 'name'])];
    }
}
