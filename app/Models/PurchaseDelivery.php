<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Livraison reçue pour un bon de commande (une commande peut arriver en plusieurs fois). */
class PurchaseDelivery extends Model
{
    protected $fillable = ['purchase_order_id', 'shop_id', 'delivered_at', 'delivery_note', 'note', 'received_by'];

    protected $casts = ['delivered_at' => 'date'];

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseDeliveryItem::class);
    }
}
