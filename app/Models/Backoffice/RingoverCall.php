<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Appel téléphonique passé ou reçu par Ringover, rapproché d'une fiche, d'une pharmacie ou d'un client. */
class RingoverCall extends Model
{
    protected $connection = 'backoffice';

    public const STATUSES = ['ringing' => 'Sonne', 'answered' => 'En cours', 'completed' => 'Abouti', 'missed' => 'Manqué', 'voicemail' => 'Messagerie', 'no_answer' => 'Sans réponse'];

    /** Appels entrants auxquels personne n'a répondu. */
    public const MISSED = ['missed', 'voicemail'];

    protected $guarded = ['id'];

    protected $hidden = ['record_url'];

    protected $casts = ['started_at' => 'datetime', 'answered_at' => 'datetime', 'ended_at' => 'datetime', 'handled_at' => 'datetime'];

    /**
     * « calls.view_all » : tous. Sinon : ses appels, ceux de ses fiches, et les appels que
     * personne ne suit encore (standard, numéro inconnu), pour que quelqu'un les reprenne.
     */
    public function scopeVisibleTo(Builder $q, StaffUser $staff): Builder
    {
        if ($staff->hasPermission('calls.view_all')) {
            return $q;
        }

        return $q->where(fn ($w) => $w->where('staff_user_id', $staff->id)
            ->orWhereHas('account', fn ($a) => $a->where('owner_id', $staff->id))
            ->orWhere(fn ($n) => $n->whereNull('staff_user_id')
                ->where(fn ($o) => $o->whereNull('crm_account_id')->orWhereHas('account', fn ($a) => $a->whereNull('owner_id')))));
    }

    public function scopeToCallBack(Builder $q): Builder
    {
        return $q->where('direction', 'inbound')->whereIn('status', self::MISSED)->whereNull('handled_at');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CrmAccount::class, 'crm_account_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'staff_user_id');
    }
}
