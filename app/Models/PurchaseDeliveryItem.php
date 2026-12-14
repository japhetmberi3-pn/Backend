<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseDeliveryItem extends Model
{
    protected $fillable = ['purchase_delivery_id', 'purchase_order_item_id', 'quantity', 'lot_number', 'expiry_date', 'batch_id'];

    protected $casts = ['expiry_date' => 'date', 'quantity' => 'integer'];

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }
}
