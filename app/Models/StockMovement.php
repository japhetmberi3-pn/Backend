<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un changement de stock d'un produit (journal append-only, alimenté par Product).
 */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['product_id', 'shop_id', 'user_id', 'actor_name', 'old_stock', 'new_stock', 'change', 'reason', 'note', 'batch_id', 'reported_at'];

    protected $casts = [
        'reported_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
