<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bon de commande fournisseur : brouillon → commandé → partiellement reçu → reçu (ou annulé). */
class PurchaseOrder extends Model
{
    public const STATUSES = ['draft' => 'Brouillon', 'ordered' => 'Commandé', 'partial' => 'Reçu en partie', 'received' => 'Reçu', 'cancelled' => 'Annulé'];

    protected $fillable = ['shop_id', 'supplier_id', 'reference', 'status', 'expected_at', 'ordered_at', 'received_at', 'cancelled_at', 'cancel_reason', 'total', 'notes', 'created_by'];

    protected $casts = ['expected_at' => 'date', 'ordered_at' => 'datetime', 'received_at' => 'datetime', 'cancelled_at' => 'datetime', 'total' => 'integer'];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(PurchaseDelivery::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function auditLabel(): string
    {
        return $this->reference;
    }
}
