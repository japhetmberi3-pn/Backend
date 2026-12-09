<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rapport « état du stock » envoyé à une pharmacie.
 *
 * lines : produits dont le stock a baissé (stock de départ, sorties, entrées, stock actuel, état) ;
 * watch : tous les produits de la pharmacie en rupture ou en stock faible au moment du rapport.
 */
class StockReport extends Model
{
    /** Même seuil que le front (« Stock faible » à 5 ou moins). */
    public const LOW_STOCK = 5;

    /** Seuil de stock faible (réglable dans Paramètres). */
    public static function lowStock(): int
    {
        return (int) \App\Services\Settings::get('low_stock_threshold', self::LOW_STOCK);
    }

    protected $fillable = ['shop_id', 'user_id', 'period_start', 'period_end', 'lines', 'watch', 'emailed_at', 'attempts', 'last_error'];

    protected $casts = [
        'lines' => 'array',
        'watch' => 'array',
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'emailed_at' => 'datetime',
    ];

    public static function state(int $stock): string
    {
        return $stock <= 0 ? 'Rupture' : ($stock <= self::lowStock() ? 'Stock faible' : 'En stock');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
