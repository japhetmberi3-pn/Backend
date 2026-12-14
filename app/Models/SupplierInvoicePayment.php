<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierInvoicePayment extends Model
{
    protected $fillable = ['supplier_invoice_id', 'date', 'amount', 'accounting_account_id', 'expense_id', 'recorded_by'];

    protected $casts = ['date' => 'date', 'amount' => 'integer'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'accounting_account_id');
    }
}
