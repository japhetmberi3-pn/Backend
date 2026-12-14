<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\Permission;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Rôles et permissions (§3). Le rôle « super administrateur » a toujours toutes les permissions.
 */
class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'roles' => Role::with('permissions:id,slug')->withCount('staff')->orderBy('id')->get()->map(fn ($r) => [
                ...$r->only(['id', 'slug', 'scope', 'name', 'description', 'is_system']),
                // Équipe MUZAYA : comptes ; officine : rattachements aux pharmacies.
                'staff_count' => $r->scope === Role::PHARMACY ? \App\Models\Backoffice\StaffPharmacy::where('role_id', $r->id)->count() : $r->staff_count,
                'permissions' => match ($r->slug) {
                    Role::SUPER_ADMIN => Permission::where('scope', Role::PLATFORM)->pluck('slug'),
                    Role::TITULAIRE => Permission::where('scope', Role::PHARMACY)->pluck('slug'),
                    default => $r->permissions->pluck('slug'),
                },
            ]),
            'permissions' => Permission::where('scope', Role::PLATFORM)->orderBy('id')->get(['slug', 'label', 'group'])->groupBy('group'),
            'pharmacy_permissions' => Permission::where('scope', Role::PHARMACY)->orderBy('id')->get(['slug', 'label', 'group'])->groupBy('group'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'scope' => ['nullable', Rule::in([Role::PLATFORM, Role::PHARMACY])],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::exists('backoffice.permissions', 'slug')->where('scope', $request->input('scope', Role::PLATFORM))],
        ]);

        $this->guardSensitivePermissions($request, $data['permissions'] ?? []);

        $slug = Str::slug($data['name'], '_');
        abort_if(Role::where('slug', $slug)->exists(), 422, 'Un rôle porte déjà ce nom.');

        $role = Role::create(['slug' => $slug, 'scope' => $data['scope'] ?? Role::PLATFORM, 'name' => $data['name'], 'description' => $data['description'] ?? null]);
        $role->permissions()->sync(Permission::whereIn('slug', $data['permissions'] ?? [])->pluck('id'));
        StaffAuditLog::record('role.created', $role, null, ['permissions' => $data['permissions'] ?? []]);

        return response()->json(['message' => 'Rôle créé.'], 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        abort_if($role->slug === Role::SUPER_ADMIN, 422, 'Le super administrateur a toujours toutes les permissions.');
        abort_if($role->slug === Role::TITULAIRE, 422, 'Le pharmacien titulaire a toujours toutes les permissions de sa pharmacie.');

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            // Un rôle ne reçoit que des permissions de sa portée (MUZAYA ou officine).
            'permissions.*' => ['string', Rule::exists('backoffice.permissions', 'slug')->where('scope', $role->scope ?? Role::PLATFORM)],
        ]);

        $this->guardSensitivePermissions($request, $data['permissions'] ?? []);

        $old = ['permissions' => $role->permissions()->pluck('slug')->all()];
        if (!$role->is_system) {
            $role->fill(collect($data)->only(['name', 'description'])->all())->save();
        }
        if (array_key_exists('permissions', $data)) {
            $role->permissions()->sync(Permission::whereIn('slug', $data['permissions'])->pluck('id'));
        }
        StaffAuditLog::record('role.updated', $role, $old, ['permissions' => $role->permissions()->pluck('slug')->all()]);

        return response()->json(['message' => 'Permissions enregistrées.']);
    }

    /** Les permissions qui donnent le contrôle des comptes ne sont accordées que par un super administrateur. */
    private function guardSensitivePermissions(Request $request, array $permissions): void
    {
        abort_if(
            array_intersect($permissions, ['admins.manage', 'roles.manage']) && !$request->user()->isSuperAdmin(),
            403,
            'Seul un super administrateur peut accorder la gestion des comptes ou des rôles.'
        );
    }

    public function destroy(Role $role): JsonResponse
    {
        abort_if($role->is_system, 422, 'Les rôles prévus par le cahier des charges ne peuvent pas être supprimés.');
        abort_if($role->staff()->exists() || \App\Models\Backoffice\StaffPharmacy::where('role_id', $role->id)->exists(), 422, 'Ce rôle est encore attribué.');

        StaffAuditLog::record('role.deleted', $role, ['name' => $role->name], null);
        $role->delete();

        return response()->json(['message' => 'Rôle supprimé.']);
    }
}
