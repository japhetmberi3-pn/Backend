<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Employés de l'officine (§3.3, §4) : création, rôle d'officine, désactivation, nouveau mot de passe.
 * Un compte existant (autre pharmacie) peut être rattaché : un utilisateur, plusieurs pharmacies.
 * Le rôle « titulaire » n'est attribué ou retiré que par l'équipe MUZAYA.
 * Enregistrer une personne ou changer son rôle est réservé au super administrateur et à
 * l'administrateur (module Personnel) ; le titulaire voit son équipe, la suspend ou la réactive.
 */
class TeamController extends OfficineController
{
    public function index(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);

        return response()->json([
            'members' => StaffPharmacy::with(['staff', 'role'])->where('shop_id', $shopId)->get()->map(fn ($m) => $this->row($m))->sortBy('name')->values(),
            'can_register' => $request->user()->hasPermission('admins.manage'),
            'roles' => Role::where('scope', Role::PHARMACY)->orderBy('id')->get(['id', 'slug', 'name', 'description']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->guardRegistrar($request);
        $shopId = $this->shopId($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255'],
            'role_id' => ['required', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PHARMACY)],
            'password' => ['nullable', Password::min(10)->letters()->numbers()],
        ]);
        $this->guardTitulaire($request, (int) $data['role_id']);

        $email = Str::lower($data['email']);
        $staff = StaffUser::where('email', $email)->first();
        if ($staff && StaffPharmacy::where('staff_user_id', $staff->id)->where('shop_id', $shopId)->exists()) {
            return response()->json(['message' => 'Cette personne fait déjà partie de l’équipe.'], 422);
        }
        if (!$staff && empty($data['password'])) {
            return response()->json(['message' => 'Indiquez un mot de passe provisoire.', 'errors' => ['password' => ['Indiquez un mot de passe provisoire.']]], 422);
        }
        // Compte existant (autre pharmacie) : rattaché, son mot de passe ne change pas.
        $staff ??= StaffUser::create(['name' => $data['name'], 'email' => $email, 'password' => $data['password'], 'role_id' => null, 'active' => true]);

        $member = StaffPharmacy::create(['staff_user_id' => $staff->id, 'shop_id' => $shopId, 'role_id' => $data['role_id'], 'active' => true]);
        StaffAuditLog::record('officine.staff.added', $staff, null, ['role' => $member->role->slug], label: $staff->name);

        return response()->json(['message' => $staff->wasRecentlyCreated ? 'Compte créé.' : 'Compte existant rattaché à la pharmacie.', 'member' => $this->row($member->load(['staff', 'role']))], 201);
    }

    public function update(Request $request, int $shop, int $member): JsonResponse
    {
        $m = $this->find($request, $member);
        $data = $request->validate([
            'role_id' => ['sometimes', 'integer', Rule::exists('backoffice.roles', 'id')->where('scope', Role::PHARMACY)],
            'active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        abort_if($m->staff_user_id === $request->user()->id, 422, 'Vous ne pouvez pas modifier votre propre accès.');
        if (isset($data['role_id']) && (int) $data['role_id'] !== $m->role_id) {
            $this->guardRegistrar($request);
        }
        $this->guardTitulaire($request, $m->role_id);
        if (isset($data['role_id'])) {
            $this->guardTitulaire($request, (int) $data['role_id']);
        }

        $old = ['role' => $m->role->slug, 'active' => $m->active];
        $m->fill(collect($data)->only(['role_id', 'active'])->all())->save();
        $m->load('role');
        StaffAuditLog::record('officine.staff.updated', $m->staff, $old, ['role' => $m->role->slug, 'active' => $m->active], $data['reason'], $m->staff->name);

        return response()->json(['message' => 'Accès mis à jour.', 'member' => $this->row($m->load('staff'))]);
    }

    /** Nouveau mot de passe provisoire (seulement pour un compte propre à cette pharmacie). */
    public function resetPassword(Request $request, int $shop, int $member): JsonResponse
    {
        $m = $this->find($request, $member);
        $data = $request->validate(['password' => ['required', Password::min(10)->letters()->numbers()], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->guardTitulaire($request, $m->role_id);
        abort_if($m->staff->isPlatform() || $m->staff->pharmacies()->count() > 1, 403, 'Ce compte est partagé avec d’autres espaces : seule l’équipe MUZAYA peut réinitialiser son mot de passe.');

        $m->staff->forceFill(['password' => $data['password'], 'password_changed_at' => null])->save();
        $m->staff->tokens()->delete();
        StaffAuditLog::record('officine.staff.password_reset', $m->staff, null, null, $data['reason'], $m->staff->name);

        return response()->json(['message' => 'Mot de passe réinitialisé. Transmettez-le par un canal sûr.']);
    }

    private function find(Request $request, int $id): StaffPharmacy
    {
        return StaffPharmacy::with(['staff', 'role'])->where('shop_id', $this->shopId($request))->findOrFail($id);
    }

    /** Seuls le super administrateur et l'administrateur enregistrent le personnel et attribuent les rôles. */
    private function guardRegistrar(Request $request): void
    {
        abort_unless($request->user()->hasPermission('admins.manage'), 403, 'Les comptes du personnel et leurs rôles sont enregistrés par l’administration PharmaConnect. Contactez-la pour ajouter une personne ou changer son rôle.');
    }

    /** Le titulaire (responsable légal) n'est nommé ou modifié que par l'équipe MUZAYA. */
    private function guardTitulaire(Request $request, int $roleId): void
    {
        $isTitulaire = Role::whereKey($roleId)->value('slug') === Role::TITULAIRE;
        abort_if($isTitulaire && !$request->user()->isPlatform(), 403, 'Le rôle de titulaire est géré par l’équipe MUZAYA.');
    }

    private function row(StaffPharmacy $m): array
    {
        return [
            'id' => $m->id,
            'staff_id' => $m->staff_user_id,
            'name' => $m->staff->name,
            'email' => $m->staff->email,
            'role' => $m->role->only(['id', 'slug', 'name']),
            'active' => $m->active && $m->staff->active,
            'last_login_at' => $m->staff->last_login_at,
            'since' => $m->created_at,
        ];
    }
}
