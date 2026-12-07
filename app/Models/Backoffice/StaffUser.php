<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Membre de l'équipe MUZAYA (compte du back-office, base « backoffice »).
 * Rien à voir avec les utilisateurs de PharmaConnect (clients, pharmacies).
 */
class StaffUser extends Authenticatable
{
    use HasApiTokens;

    protected $connection = 'backoffice';

    protected $fillable = ['name', 'email', 'password', 'role_id', 'active', 'deactivation_reason', 'last_login_at', 'last_login_ip', 'password_changed_at'];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'password' => 'hashed',
        'active' => 'boolean',
        'last_login_at' => 'datetime',
        'password_changed_at' => 'datetime',
    ];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role?->slug === Role::SUPER_ADMIN;
    }

    /** Liste des permissions (toutes pour le super administrateur). */
    public function permissionSlugs(): array
    {
        if ($this->isSuperAdmin()) {
            return Permission::pluck('slug')->all();
        }

        return $this->role?->permissions()->pluck('slug')->all() ?? [];
    }

    public function hasPermission(string $slug): bool
    {
        return $this->isSuperAdmin() || in_array($slug, $this->permissionSlugs(), true);
    }

    /** Ce que le front reçoit. */
    public function toProfile(): array
    {
        $this->loadMissing('role');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => ['slug' => $this->role?->slug, 'name' => $this->role?->name],
            'permissions' => $this->permissionSlugs(),
            'last_login_at' => $this->last_login_at,
        ];
    }
}
