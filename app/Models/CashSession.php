<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Session de caisse d'une pharmacie : de l'ouverture (fond de caisse) à la fermeture (comptage). */
class CashSession extends Model
{
    protected $fillable = [
        'shop_id', 'open_key', 'opening_float', 'opened_by', 'opened_via', 'opened_at', 'opening_note',
        'closed_at', 'closed_by', 'expected_cash', 'counted_cash', 'difference', 'closing_note',
    ];

    protected $casts = [
        'opened_at' => 'datetime', 'closed_at' => 'datetime', 'opening_float' => 'integer',
        'expected_cash' => 'integer', 'counted_cash' => 'integer', 'difference' => 'integer',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(CounterSale::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
