<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shop extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'user_id',
        'name',
        'description',
        'latitude',
        'longitude',
    ];

    /** Champs internes au back-office, jamais envoyés sur les pages publiques. */
    public const PRIVATE_FIELDS = ['verification_note', 'verified_by', 'suspension_reason'];

    protected $hidden = self::PRIVATE_FIELDS;

    protected $casts = ['latitude' => 'float', 'longitude' => 'float', 'certified_at' => 'datetime'];

    /** Distance en km (formule de haversine), null si la pharmacie n'est pas placée sur la carte. */
    public function distanceTo(float $lat, float $lng): ?float
    {
        if ($this->latitude === null || $this->longitude === null) {
            return null;
        }
        $rad = M_PI / 180;
        $a = sin(($this->latitude - $lat) * $rad / 2) ** 2
            + cos($lat * $rad) * cos($this->latitude * $rad) * sin(($this->longitude - $lng) * $rad / 2) ** 2;

        return round(6371 * 2 * asin(min(1, sqrt($a))), 2);
    }

    /** Visible sur le site : ni suspendue, ni refusée par MUZAYA. */
    public function scopePubliclyVisible($query)
    {
        return $query->where('account_status', 'active')->where('verification_status', '!=', 'rejected');
    }

    /**
     * La boutique appartient à un utilisateur (vendeur).
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Une boutique possède plusieurs produits.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function auditLabel(): string
    {
        return $this->name . ' (#' . $this->id . ')';
    }
}
