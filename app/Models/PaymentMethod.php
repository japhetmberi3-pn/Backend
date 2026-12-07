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

    public function auditLabel(): string
    {
        return 'Mode de paiement « ' . $this->name . ' »';
    }
}
