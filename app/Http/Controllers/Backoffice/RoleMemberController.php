<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Qui a ce rôle (Rôles et permissions → « Personnes qui ont ce rôle ») :
 * - rôle MUZAYA : comptes de l'équipe (un rôle par compte) ;
 * - rôle d'officine : une affectation par pharmacie (même compte possible dans plusieurs pharmacies).
 * Une personne inconnue est créée avec un mot de passe provisoire. Chaque changement est justifié et tracé.
 */
class RoleMemberController extends Controller
{
    public function index(Role $role): JsonResponse
    {
        if ($role->scope === Role::PHARMACY) {
            $rows = StaffPharmacy::with('staff:id,name,email,active,last_login_at')->where('role_id', $role->id)->orderBy('shop_id')->get();
            $shops = Shop::whereIn('id', $rows->pluck('shop_id'))->pluck('name', 'id');

            return response()->json(['members' => $rows->map(fn ($m) => [
                'id' => $m->id, 'staff_id' => $m->staff_user_id, 'name' => $m->staff?->name, 'email' => $m->staff?->email,
                'active' => $m->active && $m->staff?->active, 'last_login_at' => $m->staff?->last_login_at,
                'pharmacy' => ['id' => $m->shop_id, 'name' => $shops[$m->shop_id] ?? "Pharmacie #{$m->shop_id}"],
            ])->values()]);
        }

        return response()->json(['members' => StaffUser::where('role_id', $role->id)->orderBy('name')->get()->map(fn ($s) => [
            'id' => $s->id, 'staff_id' => $s->id, 'name' => $s->name, 'email' => $s->email, 'active' => $s->active, 'last_login_at' => $s->last_login_at, 'pharmacy' => null,
        ])]);
    }

    public function store(Request $request, Role $role): JsonResponse
    {
        $pharmacy = $role->scope === Role::PHARMACY;
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:150'],
            'password' => ['nullable', Password::min(10)->letters()->numbers()],
            'shop_id' => [$pharmacy ? 'required' : 'prohibited', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ], ['shop_id.required' => 'Choisissez la pharmacie.']);
        abort_if($role->slug === Role::SUPER_ADMIN && !$request->user()->isSuperAdmin(), 403, 'Seul un super administrateur peut attribuer ce rôle.');

        $email = Str::lower($data['email']);
        $staff = StaffUser::where('email', $email)->first();
        if (!$staff && (blank($data['name'] ?? null) || blank($data['password'] ?? null))) {
            throw ValidationException::withMessages(array_filter([
                'name' => blank($data['name'] ?? null) ? 'Nouvelle personne : indiquez son nom.' : null,
                'password' => blank($data['password'] ?? null) ? 'Nouvelle personne : indiquez un mot de passe provisoire.' : null,
            ]));
        }

        if ($pharmacy) {
            $shop = Shop::findOrFail($data['shop_id']);
            abort_if($staff?->isSuperAdmin(), 422, 'Ce compte est celui d’un super administrateur : il a déjà accès à toutes les officines.');
            $staff ??= StaffUser::create(['name' => $data['name'], 'email' => $email, 'password' => $data['password'], 'role_id' => null, 'active' => true]);
            $old = StaffPharmacy::where('staff_user_id', $staff->id)->where('shop_id', $shop->id)->first();
            StaffPharmacy::updateOrCreate(['staff_user_id' => $staff->id, 'shop_id' => $shop->id], ['role_id' => $role->id, 'active' => true]);
            StaffAuditLog::record('role.member_added', $staff, $old ? ['role' => $old->role?->slug, 'pharmacie' => $shop->name] : null, ['role' => $role->slug, 'pharmacie' => $shop->name], $data['reason'], $staff->name);

            return response()->json(['message' => "{$staff->name} a maintenant le rôle « {$role->name} » à {$shop->name}." . ($staff->wasRecentlyCreated ? ' Compte créé : transmettez le mot de passe provisoire.' : '')], 201);
        }

        if ($staff) {
            abort_if($staff->id === $request->user()->id, 422, 'Vous ne pouvez pas changer votre propre rôle.');
            abort_if($staff->isSuperAdmin() && !$request->user()->isSuperAdmin(), 403, 'Seul un super administrateur peut modifier un super administrateur.');
            $this->keepOneSuperAdmin($staff, $role->id);
        }
        $oldRole = $staff?->role?->slug;
        $staff ??= StaffUser::create(['name' => $data['name'], 'email' => $email, 'password' => $data['password'], 'role_id' => $role->id, 'active' => true]);
        $staff->forceFill(['role_id' => $role->id])->save();
        // Nouveaux droits : on ferme ses sessions pour qu'il se reconnecte avec le bon menu.
        if (!$staff->wasRecentlyCreated) {
            $staff->tokens()->delete();
        }
        StaffAuditLog::record('role.member_added', $staff, $oldRole ? ['role' => $oldRole] : null, ['role' => $role->slug], $data['reason'], $staff->name);

        return response()->json(['message' => "{$staff->name} a maintenant le rôle « {$role->name} »." . ($staff->wasRecentlyCreated ? ' Compte créé : transmettez le mot de passe provisoire.' : ' Ses sessions ont été fermées : il verra son nouveau menu à la reconnexion.')], 201);
    }

    /** Retirer le rôle : compte MUZAYA sans rôle (plus d'accès plateforme), ou affectation d'officine supprimée. */
    public function destroy(Request $request, Role $role, int $member): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);

        if ($role->scope === Role::PHARMACY) {
            $m = StaffPharmacy::with('staff')->where('role_id', $role->id)->findOrFail($member);
            $shop = Shop::find($m->shop_id);
            $m->delete();
            StaffAuditLog::record('role.member_removed', $m->staff, ['role' => $role->slug, 'pharmacie' => $shop?->name], null, $data['reason'], $m->staff?->name);

            return response()->json(['message' => "Rôle retiré : {$m->staff?->name} n’a plus accès à " . ($shop?->name ?? 'cette pharmacie') . '.']);
        }

        $staff = StaffUser::where('role_id', $role->id)->findOrFail($member);
        abort_if($staff->id === $request->user()->id, 422, 'Vous ne pouvez pas retirer votre propre rôle.');
        abort_if($staff->isSuperAdmin() && !$request->user()->isSuperAdmin(), 403, 'Seul un super administrateur peut modifier un super administrateur.');
        $this->keepOneSuperAdmin($staff, null);
        $staff->forceFill(['role_id' => null])->save();
        $staff->tokens()->delete();
        StaffAuditLog::record('role.member_removed', $staff, ['role' => $role->slug], null, $data['reason'], $staff->name);

        return response()->json(['message' => "Rôle retiré : {$staff->name} n’a plus accès aux modules de l’équipe PharmaConnect."]);
    }

    /** Il reste toujours au moins un super administrateur actif. */
    private function keepOneSuperAdmin(StaffUser $staff, ?int $newRoleId): void
    {
        $super = Role::where('slug', Role::SUPER_ADMIN)->value('id');
        if ($staff->role_id === $super && $newRoleId !== $super) {
            abort_if(StaffUser::where('role_id', $super)->where('active', true)->where('id', '!=', $staff->id)->doesntExist(), 422, 'Il doit rester au moins un super administrateur actif.');
        }
    }
}
