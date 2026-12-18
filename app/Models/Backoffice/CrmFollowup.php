<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Relance ou rendez-vous programmé. */
class CrmFollowup extends Model
{
    protected $connection = 'backoffice';

    public const TYPES = ['appel' => 'Appel', 'rendez_vous' => 'Rendez-vous', 'visite' => 'Visite', 'whatsapp' => 'WhatsApp', 'message' => 'E-mail ou SMS'];

    protected $guarded = ['id'];

    protected $casts = ['due_at' => 'datetime', 'done_at' => 'datetime', 'reminded_at' => 'datetime'];

    public function scopeVisibleTo(Builder $q, StaffUser $staff): Builder
    {
        return $staff->hasPermission('crm.supervise') ? $q
            : $q->whereHas('account', fn ($a) => $a->where('owner_id', $staff->id));
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CrmAccount::class, 'crm_account_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'assigned_to');
    }
}
