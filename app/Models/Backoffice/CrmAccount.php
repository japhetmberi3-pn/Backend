<?php

namespace App\Models\Backoffice;

use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Fiche commerciale : une pharmacie prospectée, puis partenaire (shop_id renseigné une fois inscrite). */
class CrmAccount extends Model
{
    protected $connection = 'backoffice';

    public const STAGES = [
        'nouveau' => 'Nouveau prospect',
        'contacte' => 'Premier contact effectué',
        'presentation' => 'Présentation de PharmaConnect',
        'negociation' => 'Négociation en cours',
        'accepte' => 'Partenariat accepté',
        'actif' => 'Partenaire actif',
        'arrete' => 'Partenariat suspendu ou abandonné',
    ];

    /** Étapes où l'on attend encore une action du commercial. */
    public const OPEN_STAGES = ['nouveau', 'contacte', 'presentation', 'negociation', 'accepte'];

    public const HEALTH = ['actif' => 'Active', 'en_baisse' => 'En baisse', 'inactif' => 'Inactive'];

    public const SOURCES = ['terrain' => 'Visite de terrain', 'telephone' => 'Appel', 'recommandation' => 'Recommandation', 'site' => 'Site ou e-mail', 'reseaux' => 'Réseaux sociaux', 'evenement' => 'Événement', 'autre' => 'Autre'];

    protected $guarded = ['id'];

    protected $casts = ['stage_changed_at' => 'datetime', 'integrated_at' => 'date:Y-m-d', 'last_contact_at' => 'datetime', 'archived_at' => 'datetime', 'activity_at' => 'datetime', 'health_checked_at' => 'datetime', 'health_alerted_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (CrmAccount $a) {
            $a->phone_e164 = PhoneNumber::normalize($a->phone);
            $a->phone2_e164 = PhoneNumber::normalize($a->phone2);
        });
    }

    /** Un commercial ne voit que ses fiches ; avec « crm.supervise », toutes. */
    public function scopeVisibleTo(Builder $q, StaffUser $staff): Builder
    {
        return $staff->hasPermission('crm.supervise') ? $q : $q->where('owner_id', $staff->id);
    }

    public function scopeWithPhone(Builder $q, string $e164): Builder
    {
        return $q->where(fn ($w) => $w->where('phone_e164', $e164)->orWhere('phone2_e164', $e164));
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'owner_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(CrmActivity::class);
    }

    public function followups(): HasMany
    {
        return $this->hasMany(CrmFollowup::class);
    }

    public function calls(): HasMany
    {
        return $this->hasMany(RingoverCall::class);
    }
}
