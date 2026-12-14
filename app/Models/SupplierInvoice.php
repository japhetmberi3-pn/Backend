<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Facture d'un fournisseur ; chaque règlement crée une dépense en comptabilité. */
class SupplierInvoice extends Model
{
    public const STATUSES = ['unpaid' => 'À payer', 'partial' => 'Payée en partie', 'paid' => 'Payée', 'cancelled' => 'Annulée'];

    protected $fillable = ['shop_id', 'supplier_id', 'purchase_order_id', 'number', 'invoice_date', 'due_date', 'amount', 'paid_amount', 'status', 'note', 'recorded_by', 'cancelled_at', 'cancel_reason'];

    protected $casts = ['invoice_date' => 'date', 'due_date' => 'date', 'amount' => 'integer', 'paid_amount' => 'integer', 'cancelled_at' => 'datetime'];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierInvoicePayment::class);
    }

    public function overdue(): bool
    {
        return in_array($this->status, ['unpaid', 'partial'], true) && $this->due_date && $this->due_date->lt(today());
    }

    public function auditLabel(): string
    {
        return 'Facture ' . $this->number;
    }
}
