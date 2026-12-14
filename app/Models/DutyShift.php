<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une période de garde d'une pharmacie (ex. samedi 8 h → lundi 8 h). */
class DutyShift extends Model
{
    protected $fillable = ['shop_id', 'starts_at', 'ends_at', 'note', 'published', 'created_by_name'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'published' => 'boolean'];

    /** Durée maximale d'une garde saisie d'un coup. */
    public const MAX_DAYS = 31;

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** Gardes visibles du public : publiées, pharmacie active. */
    public function scopeVisible(Builder $q): Builder
    {
        return $q->where('published', true)->whereHas('shop', fn ($s) => $s->publiclyVisible());
    }

    public function scopeCurrent(Builder $q): Builder
    {
        return $q->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }

    /** Identifiants des pharmacies de garde en ce moment. */
    public static function onDutyShopIds(): array
    {
        return static::visible()->current()->pluck('shop_id')->unique()->values()->all();
    }
}
