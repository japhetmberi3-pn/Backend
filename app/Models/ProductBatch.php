<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lot d'un produit reçu par une officine : numéro, date de péremption, quantité restante (§8).
 */
class ProductBatch extends Model
{
    /** Alerte « proche de la péremption » : moins de 90 jours. */
    public const EXPIRY_ALERT_DAYS = 90;

    /** Délai d'alerte de péremption (réglable dans Paramètres). */
    public static function alertDays(): int
    {
        return (int) \App\Services\Settings::get('expiry_alert_days', self::EXPIRY_ALERT_DAYS);
    }

    protected $fillable = ['shop_id', 'product_id', 'lot_number', 'expiry_date', 'quantity', 'remaining', 'supplier', 'received_by', 'withdrawn_at'];

    protected $casts = ['expiry_date' => 'date', 'withdrawn_at' => 'datetime', 'quantity' => 'integer', 'remaining' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Lots encore en rayon. */
    public function scopeInStock($query)
    {
        return $query->whereNull('withdrawn_at')->where('remaining', '>', 0);
    }

    public function status(): string
    {
        return match (true) {
            $this->withdrawn_at !== null => 'withdrawn',
            $this->remaining <= 0 => 'empty',
            $this->expiry_date->isPast() => 'expired',
            $this->expiry_date->lte(now()->addDays(self::alertDays())) => 'expiring',
            default => 'ok',
        };
    }
}
