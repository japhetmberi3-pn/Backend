<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    protected $connection = 'backoffice';

    protected $fillable = ['slug', 'scope', 'name', 'description', 'is_system'];

    protected $casts = ['is_system' => 'boolean'];

    public const SUPER_ADMIN = 'super_admin';

    public const PLATFORM = 'platform';

    /** Rôle d'officine (attribué pour une pharmacie précise). */
    public const PHARMACY = 'pharmacy';

    public const TITULAIRE = 'titulaire';

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    public function staff(): HasMany
    {
        return $this->hasMany(StaffUser::class);
    }
}
