<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rattachement d'un compte du back-office à une pharmacie, avec son rôle d'officine
 * (titulaire, gestionnaire, caissier, préparateur, comptable…).
 */
class StaffPharmacy extends Model
{
    protected $connection = 'backoffice';

    protected $table = 'staff_pharmacy';

    protected $fillable = ['staff_user_id', 'shop_id', 'role_id', 'active'];

    protected $casts = ['active' => 'boolean', 'shop_id' => 'integer'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'staff_user_id');
    }
}
