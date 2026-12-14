<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffLoginLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Module « Personnel » : le super administrateur et l'administrateur général enregistrent
 * CHAQUE personne qui accède au back-office — équipe PharmaConnect (rôle MUZAYA) et employés
 * des officines (rôle dans une ou plusieurs pharmacies). Création, rôle, rattachements,
 * désactivation, mot de passe, double authentification. Il reste toujours au moins un super administrateur actif.
 */
class AdminController extends Controller
{
    /** Tout le personnel : ?type=platform|pharmacy, ?shop_id=, ?search=, ?status=active|inactive. */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'type' => ['nullable', Rule::in(['platform', 'pharmacy', 'none'])],
            'shop_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);
        $staff = StaffUser::with(['role:id,slug,name,scope', 'pharmacies.role:id,slug,name'])
            ->when(($v['type'] ?? null) === 'platform', fn ($q) => $q->whereHas('role', fn ($r) => $r->where('scope', Role::PLATFORM)))
            ->when(($v['type'] ?? null) === 'pharmacy', fn ($q) => $q->whereHas('pharmacies'))
            ->when(($v['type'] ?? null) === 'none', fn ($q) => $q->whereNull('role_id')->whereDoesntHave('pharmacies'))
            ->when($v['shop_id'] ?? null, fn ($q, $id) => $q->whereHas('pharmacies', fn ($p) => $p->where('shop_id', $id)))
            ->when($v['search'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('name', 'like', '%' . addcslashes($t, '%_\\') . '%')->orWhere('email', 'like', '%' . addcslashes($t, '%_\\') . '%')))
            ->when($v['status'] ?? null, fn ($q, $st) => $q->where('active', $st === 'active'))
            ->orderBy('name')->limit(500)->get();
        $shops = Shop::whereIn('id', $staff->flatMap(fn ($s) => $s->pharmacies->pluck('shop_id'))->unique())->pluck('name', 'id');

        return response()->json($staff->map(fn ($s) => $this->row($s, $shops)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', Rule::unique('backoffice.staff_users', 'email')],
            'role_id' => ['nullable', 'required_without:assignments', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PLATFORM)],
            'assignments' => ['nullable', 'required_without:role_id', 'array', 'min:1', 'max:20'],
            'assignments.*.shop_id' => ['required', 'integer', 'distinct'],
            'assignments.*.role_id' => ['required', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PHARMACY)],
            'password' => ['required', Password::min(10)->letters()->numbers()],
        ], [
            'role_id.required_without' => 'Choisissez un rôle dans l’équipe PharmaConnect ou rattachez la personne à une pharmacie.',
            'assignments.required_without' => 'Choisissez un rôle dans l’équipe PharmaConnect ou rattachez la personne à une pharmacie.',
            'assignments.*.shop_id.distinct' => 'Cette pharmacie est choisie deux fois.',
        ]);
        if (!empty($data['role_id'])) {
            $this->guardSuperAdminRole($request, (int) $data['role_id']);
            abort_if(!empty($data['assignments']) && Role::whereKey($data['role_id'])->value('slug') === Role::SUPER_ADMIN, 422, 'Un super administrateur voit déjà toutes les pharmacies : ne le rattachez à aucune.');
        }
        foreach ($data['assignments'] ?? [] as $i => $a) {
            if (!Shop::whereKey($a['shop_id'])->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(["assignments.{$i}.shop_id" => 'Pharmacie introuvable.']);
            }
        }

        $staff = DB::connection('backoffice')->transaction(function () use ($data) {
            $staff = StaffUser::create(['name' => $data['name'], 'email' => strtolower($data['email']), 'password' => $data['password'], 'role_id' => $data['role_id'] ?? null, 'active' => true]);
            foreach ($data['assignments'] ?? [] as $a) {
                StaffPharmacy::create(['staff_user_id' => $staff->id, 'shop_id' => $a['shop_id'], 'role_id' => $a['role_id'], 'active' => true]);
            }

            return $staff;
        });
        $staff->load(['role', 'pharmacies.role']);
        $shops = Shop::whereIn('id', $staff->pharmacies->pluck('shop_id'))->pluck('name', 'id');
        StaffAuditLog::record('admin.created', $staff, null, [
            'name' => $staff->name, 'email' => $staff->email, 'role' => $staff->role?->slug,
            'pharmacies' => $staff->pharmacies->map(fn ($m) => ($shops[$m->shop_id] ?? $m->shop_id) . ' : ' . $m->role->name)->all() ?: null,
        ], label: $staff->name);

        return response()->json(['message' => "Compte de {$staff->name} créé. Transmettez-lui son mot de passe provisoire par un canal sûr.", 'admin' => $this->row($staff, $shops)], 201);
    }

    /**
     * Supprimer définitivement un compte (après confirmation dans le back-office).
     * Ses sessions, rattachements et notifications disparaissent ; le journal garde la trace de ses actions.
     */
    public function destroy(Request $request, StaffUser $admin): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        abort_if($admin->id === $request->user()->id, 422, 'Vous ne pouvez pas supprimer votre propre compte.');
        $this->guardSuperAdminTarget($request, $admin);
        if ($admin->isSuperAdmin()) {
            abort_if(StaffUser::where('role_id', $admin->role_id)->where('active', true)->where('id', '!=', $admin->id)->doesntExist(), 422, 'Il doit rester au moins un super administrateur actif.');
        }

        $before = ['name' => $admin->name, 'email' => $admin->email, 'role' => $admin->role?->slug, 'pharmacies' => $admin->pharmacies()->count()];
        StaffAuditLog::record('admin.deleted', $admin, $before, null, $data['reason'], $admin->name);
        DB::connection('backoffice')->transaction(function () use ($admin) {
            $admin->tokens()->delete();
            DB::connection('backoffice')->table('staff_password_resets')->where('email', $admin->email)->delete();
            $admin->delete();
        });

        return response()->json(['message' => "Le compte de {$before['name']} a été supprimé."]);
    }

    /** Rattacher une personne à une pharmacie avec un rôle d'officine. */
    public function storeAssignment(Request $request, StaffUser $admin): JsonResponse
    {
        $data = $request->validate([
            'shop_id' => ['required', 'integer'],
            'role_id' => ['required', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PHARMACY)],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $this->guardSuperAdminTarget($request, $admin);
        abort_if($admin->isSuperAdmin(), 422, 'Un super administrateur voit déjà toutes les pharmacies.');
        $shop = Shop::findOrFail($data['shop_id']);
        abort_if(StaffPharmacy::where('staff_user_id', $admin->id)->where('shop_id', $shop->id)->exists(), 422, "{$admin->name} est déjà rattaché à {$shop->name} : changez plutôt son rôle.");

        $m = StaffPharmacy::create(['staff_user_id' => $admin->id, 'shop_id' => $shop->id, 'role_id' => $data['role_id'], 'active' => true]);
        StaffAuditLog::record('admin.assignment_added', $admin, null, ['pharmacie' => $shop->name, 'role' => $m->role->slug], $data['reason'], $admin->name);

        return response()->json(['message' => "{$admin->name} est rattaché à {$shop->name} ({$m->role->name})."], 201);
    }

    /** Changer le rôle dans la pharmacie, suspendre ou réactiver le rattachement. */
    public function updateAssignment(Request $request, StaffUser $admin, int $assignment): JsonResponse
    {
        $m = StaffPharmacy::with('role')->where('staff_user_id', $admin->id)->findOrFail($assignment);
        $data = $request->validate([
            'role_id' => ['sometimes', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PHARMACY)],
            'active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $this->guardSuperAdminTarget($request, $admin);
        $old = ['role' => $m->role->slug, 'active' => $m->active];
        $m->fill(collect($data)->only(['role_id', 'active'])->all())->save();
        $m->load('role');
        StaffAuditLog::record('admin.assignment_updated', $admin, $old, ['pharmacie' => Shop::whereKey($m->shop_id)->value('name'), 'role' => $m->role->slug, 'active' => $m->active], $data['reason'], $admin->name);

        return response()->json(['message' => 'Rattachement mis à jour.']);
    }

    public function destroyAssignment(Request $request, StaffUser $admin, int $assignment): JsonResponse
    {
        $m = StaffPharmacy::with('role')->where('staff_user_id', $admin->id)->findOrFail($assignment);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        $this->guardSuperAdminTarget($request, $admin);
        $shop = Shop::whereKey($m->shop_id)->value('name');
        $m->delete();
        StaffAuditLog::record('admin.assignment_removed', $admin, ['pharmacie' => $shop, 'role' => $m->role->slug], null, $data['reason'], $admin->name);

        return response()->json(['message' => "{$admin->name} n’a plus accès à " . ($shop ?? 'cette pharmacie') . '.']);
    }

    public function update(Request $request, StaffUser $admin): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'role_id' => ['sometimes', 'nullable', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PLATFORM)],
            'active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $this->guardSuperAdminTarget($request, $admin);
        abort_if(!empty($data['role_id']) && Role::whereKey($data['role_id'])->value('slug') === Role::SUPER_ADMIN && $admin->pharmacies()->exists(), 422, 'Retirez d’abord ses rattachements aux pharmacies : un super administrateur les voit déjà toutes.');

        $me = $request->user();
        if ($admin->id === $me->id && (array_key_exists('role_id', $data) || ($data['active'] ?? true) === false)) {
            return response()->json(['message' => 'Vous ne pouvez ni changer votre propre rôle ni désactiver votre propre compte.'], 422);
        }
        if (isset($data['role_id'])) {
            $this->guardSuperAdminRole($request, (int) $data['role_id']);
        }

        $old = ['name' => $admin->name, 'role' => $admin->role?->slug, 'active' => $admin->active];
        $admin->fill(collect($data)->only(['name', 'role_id'])->all());
        if (array_key_exists('active', $data)) {
            $admin->active = $data['active'];
            $admin->deactivation_reason = $data['active'] ? null : $data['reason'];
        }

        // Toujours au moins un super administrateur actif.
        $superId = Role::where('slug', Role::SUPER_ADMIN)->value('id');
        if ($admin->getOriginal('role_id') == $superId && ($admin->role_id != $superId || !$admin->active)
            && StaffUser::where('role_id', $superId)->where('active', true)->where('id', '!=', $admin->id)->doesntExist()) {
            return response()->json(['message' => 'Il doit rester au moins un super administrateur actif.'], 422);
        }

        $roleChanged = $admin->isDirty('role_id');
        $admin->save();
        if (!$admin->active || $roleChanged) {
            $admin->tokens()->delete();
        }
        $admin->load(['role', 'pharmacies.role']);
        StaffAuditLog::record('admin.updated', $admin, $old, ['name' => $admin->name, 'role' => $admin->role?->slug, 'active' => $admin->active], $data['reason'], $admin->name);

        return response()->json(['message' => 'Compte mis à jour.', 'admin' => $this->row($admin)]);
    }

    /** Réinitialisation sécurisée : nouveau mot de passe provisoire, sessions fermées. */
    public function resetPassword(Request $request, StaffUser $admin): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', Password::min(10)->letters()->numbers()],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $this->guardSuperAdminTarget($request, $admin);

        $admin->forceFill(['password' => $data['password'], 'password_changed_at' => null])->save();
        $admin->tokens()->delete();
        StaffAuditLog::record('admin.password_reset', $admin, null, null, $data['reason'], $admin->name);

        return response()->json(['message' => 'Mot de passe réinitialisé. Transmettez-le à la personne par un canal sûr.']);
    }

    /** Téléphone perdu : l'administrateur désactive la double authentification (motif obligatoire). */
    public function resetTwoFactor(Request $request, StaffUser $admin): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        $this->guardSuperAdminTarget($request, $admin);
        abort_if($admin->id === $request->user()->id, 422, 'Gérez votre propre double authentification dans Mon compte.');

        \App\Services\StaffTwoFactor::disable($admin);
        $admin->tokens()->delete();
        StaffAuditLog::record('admin.two_factor_reset', $admin, null, null, $data['reason'], $admin->name);

        return response()->json(['message' => 'Double authentification réinitialisée : la personne devra la reconfigurer à sa prochaine connexion si elle est obligatoire.', 'admin' => $this->row($admin)]);
    }

    public function logins(StaffUser $admin): JsonResponse
    {
        return response()->json(StaffLoginLog::where('staff_user_id', $admin->id)->latest('created_at')->limit(50)->get());
    }

    /**
     * Seul un super administrateur peut modifier, désactiver ou réinitialiser un super administrateur
     * (sinon un rôle « gestion des comptes » pourrait prendre le contrôle du back-office).
     */
    private function guardSuperAdminTarget(Request $request, StaffUser $admin): void
    {
        abort_if($admin->isSuperAdmin() && !$request->user()->isSuperAdmin(), 403, 'Seul un super administrateur peut modifier un super administrateur.');
    }

    /** Seul un super administrateur peut donner le rôle de super administrateur. */
    private function guardSuperAdminRole(Request $request, int $roleId): void
    {
        abort_if(Role::whereKey($roleId)->value('slug') === Role::SUPER_ADMIN && !$request->user()->isSuperAdmin(), 403, 'Seul un super administrateur peut attribuer ce rôle.');
    }

    private function row(StaffUser $s, $shops = null): array
    {
        $s->loadMissing('pharmacies.role');
        $shops ??= Shop::whereIn('id', $s->pharmacies->pluck('shop_id'))->pluck('name', 'id');

        return [
            ...$s->only(['id', 'name', 'email', 'active', 'deactivation_reason', 'last_login_at', 'last_login_ip', 'created_at']),
            'role' => $s->role?->only(['id', 'slug', 'name']),
            'two_factor' => \App\Services\StaffTwoFactor::enabled($s),
            'assignments' => $s->pharmacies->map(fn ($m) => [
                'id' => $m->id, 'active' => (bool) $m->active,
                'shop' => ['id' => $m->shop_id, 'name' => $shops[$m->shop_id] ?? "Pharmacie #{$m->shop_id}"],
                'role' => $m->role?->only(['id', 'slug', 'name']),
            ])->values(),
        ];
    }
}
