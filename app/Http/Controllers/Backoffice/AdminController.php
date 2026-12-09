<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffLoginLog;
use App\Models\Backoffice\StaffUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Comptes administrateurs du back-office (§3.1) : création, rôle, désactivation,
 * réinitialisation du mot de passe. Il reste toujours au moins un super administrateur actif.
 */
class AdminController extends Controller
{
    public function index(): JsonResponse
    {
        // Équipe MUZAYA seulement ; les employés d'officine se gèrent dans le dossier de leur pharmacie.
        return response()->json(StaffUser::with('role:id,slug,name,scope')->whereHas('role', fn ($r) => $r->where('scope', Role::PLATFORM))->orderBy('name')->get()->map(fn ($s) => $this->row($s)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', Rule::unique('backoffice.staff_users', 'email')],
            'role_id' => ['required', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PLATFORM)],
            'password' => ['required', Password::min(10)->letters()->numbers()],
        ]);
        $this->guardSuperAdminRole($request, (int) $data['role_id']);

        $staff = StaffUser::create([...$data, 'email' => strtolower($data['email']), 'active' => true]);
        StaffAuditLog::record('admin.created', $staff, null, ['name' => $staff->name, 'email' => $staff->email, 'role' => $staff->role->slug], label: $staff->name);

        return response()->json(['message' => 'Compte administrateur créé.', 'admin' => $this->row($staff->load('role'))], 201);
    }

    public function update(Request $request, StaffUser $admin): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'role_id' => ['sometimes', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PLATFORM)],
            'active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $this->guardSuperAdminTarget($request, $admin);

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

        $admin->save();
        if (!$admin->active) {
            $admin->tokens()->delete();
        }
        $admin->load('role');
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

    private function row(StaffUser $s): array
    {
        return [
            ...$s->only(['id', 'name', 'email', 'active', 'deactivation_reason', 'last_login_at', 'last_login_ip', 'created_at']),
            'role' => $s->role?->only(['id', 'slug', 'name']),
        ];
    }
}
