<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PaymentMethod extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'code',
        'name',
        'description',
        'enabled',
        'position',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        // « À venir » : affiché grisé, ni sélectionnable ni activable (pas modifiable par l'API).
        'coming_soon' => 'boolean',
        'position' => 'integer',
    ];

    /**
     * Modes proposés aux clients, dans l'ordre d'affichage.
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true)->orderBy('position');
    }

    /** Mobile Money n'est « à venir » que tant qu'aucun fournisseur de paiement n'est branché. */
    public function getComingSoonAttribute($value): bool
    {
        return $this->code === 'mobile_money' ? !\App\Services\Payments\MobileMoney::configured() : (bool) $value;
    }

        public function auditLabel(): string
    {
        return 'Mode de paiement « ' . $this->name . ' »';
    }
}
