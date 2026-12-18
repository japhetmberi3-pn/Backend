<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Compte du back-office unique (base « backoffice ») :
 * - équipe MUZAYA : rôle « plateforme » (role_id), visibilité globale selon ses permissions ;
 * - équipe d'officine : rattachée à une ou plusieurs pharmacies (staff_pharmacy), un rôle d'officine par pharmacie.
 * Un même compte peut cumuler les deux. Distinct des comptes clients/pharmaciens du site PharmaConnect.
 */
class StaffUser extends Authenticatable
{
    use HasApiTokens;

    protected $connection = 'backoffice';

    protected $fillable = ['name', 'email', 'password', 'role_id', 'active', 'deactivation_reason', 'last_login_at', 'last_login_ip', 'password_changed_at', 'notification_preferences', 'ringover_user_id', 'ringover_number', 'phone_extension'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    protected $casts = [
        'notification_preferences' => 'array',
        'password' => 'hashed',
        'active' => 'boolean',
        'last_login_at' => 'datetime',
        'password_changed_at' => 'datetime',
        'two_factor_confirmed_at' => 'datetime',
    ];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function pharmacies(): HasMany
    {
        return $this->hasMany(StaffPharmacy::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role?->slug === Role::SUPER_ADMIN;
    }

    /** Membre de l'équipe MUZAYA (rôle plateforme). */
    public function isPlatform(): bool
    {
        return $this->role_id !== null && ($this->role?->scope ?? Role::PLATFORM) === Role::PLATFORM;
    }

    /** Permissions « plateforme » (toutes pour le super administrateur). */
    public function permissionSlugs(): array
    {
        if ($this->isSuperAdmin()) {
            return Permission::where('scope', Role::PLATFORM)->pluck('slug')->all();
        }

        return $this->isPlatform() ? $this->role->permissions()->where('scope', Role::PLATFORM)->pluck('slug')->all() : [];
    }

    /** Rattachement actif à une pharmacie. */
    public function membership(int $shopId): ?StaffPharmacy
    {
        return $this->pharmacies()->with('role.permissions')->where('shop_id', $shopId)->where('active', true)->first();
    }

    /**
     * Permissions dans une pharmacie : celles du rôle d'officine ; pour l'équipe MUZAYA,
     * tout pour le super administrateur, consultation seule avec « pharmacies.view » (§19).
     */
    public function pharmacyPermissions(int $shopId): array
    {
        $all = fn () => Permission::where('scope', Role::PHARMACY)->pluck('slug');
        if ($this->isSuperAdmin()) {
            return $all()->all();
        }
        $membership = $this->membership($shopId);
        // Le titulaire dirige sa pharmacie : il voit et surveille tout, y compris les modules ajoutés plus tard.
        if ($membership?->role?->slug === Role::TITULAIRE) {
            return $all()->all();
        }
        $own = $membership?->role?->permissions->where('scope', Role::PHARMACY)->pluck('slug') ?? collect();
        if ($this->isPlatform() && $this->hasPermission('pharmacies.view')) {
            $own = $own->merge($all()->filter(fn ($p) => $p === 'officine.dashboard' || str_ends_with($p, '.view')));
        }
        // Module « Stocks » : l'équipe PharmaConnect ajoute des médicaments, réapprovisionne, corrige et retire les lots de toutes les pharmacies.
        if ($this->isPlatform() && $this->hasPermission('stock.manage')) {
            $own = $own->merge(['officine.dashboard', 'officine.products.view', 'officine.products.manage', 'officine.stock.view', 'officine.stock.manage']);
        }
        // Comptabilité consolidée MUZAYA : consultation des comptes et de la caisse de chaque officine.
        if ($this->isPlatform() && $this->hasPermission('accounting.view')) {
            $own = $own->merge(['officine.dashboard', 'officine.accounting.view', 'officine.finance.view']);
        }

        return $own->unique()->values()->all();
    }

    public function canInPharmacy(int $shopId, string $permission): bool
    {
        return in_array($permission, $this->pharmacyPermissions($shopId), true);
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
            'role' => $this->isPlatform() ? ['slug' => $this->role?->slug, 'name' => $this->role?->name] : null,
            'platform' => $this->isPlatform(),
            'permissions' => $this->permissionSlugs(),
            // Espaces d'officine accessibles (pharmacies actives et visibles côté données).
            'pharmacies' => $this->pharmaciesProfile(),
            'last_login_at' => $this->last_login_at,
            'two_factor' => \App\Services\StaffTwoFactor::enabled($this),
            'two_factor_setup_required' => \App\Services\StaffTwoFactor::mustSetUp($this),
        ];
    }

    /** Pharmacies rattachées, avec le rôle et les permissions dans chacune. */
    public function pharmaciesProfile(): array
    {
        $links = $this->pharmacies()->with('role')->where('active', true)->get();
        $names = \App\Models\Shop::on('pharma')->whereIn('id', $links->pluck('shop_id'))->pluck('name', 'id');

        return $links->filter(fn ($l) => isset($names[$l->shop_id]))->map(fn ($l) => [
            'id' => $l->shop_id,
            'name' => $names[$l->shop_id],
            'role' => ['slug' => $l->role->slug, 'name' => $l->role->name],
            'permissions' => $this->pharmacyPermissions($l->shop_id),
        ])->values()->all();
    }
}
