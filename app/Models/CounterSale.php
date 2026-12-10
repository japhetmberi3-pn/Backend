<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Vente au comptoir (caisse de l'officine). */
class CounterSale extends Model
{
    protected $fillable = [
        'shop_id', 'cash_session_id', 'number', 'total', 'items_count', 'payment_method', 'amount_received', 'change_given',
        'payment_reference', 'customer_name', 'customer_phone', 'prescription_checked', 'prescription_ref',
        'seller_name', 'seller_via', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason',
    ];

    protected $casts = [
        'total' => 'integer', 'items_count' => 'integer', 'amount_received' => 'integer', 'change_given' => 'integer',
        'prescription_checked' => 'boolean', 'cancelled_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(CounterSaleItem::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CashSession::class, 'cash_session_id');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
