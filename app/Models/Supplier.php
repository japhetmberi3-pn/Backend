<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Fournisseur d'une officine (grossiste, laboratoire…). */
class Supplier extends Model
{
    protected $fillable = ['shop_id', 'name', 'contact_name', 'phone', 'email', 'address', 'payment_terms_days', 'notes', 'active'];

    protected $casts = ['active' => 'boolean', 'payment_terms_days' => 'integer'];

    public function orders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }
}
