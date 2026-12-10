<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dépense d'une officine (jamais supprimée : une erreur s'annule avec un motif). */
class Expense extends Model
{
    protected $fillable = [
        'shop_id', 'date', 'expense_category_id', 'accounting_account_id', 'label', 'amount', 'supplier', 'reference', 'note',
        'recorded_by', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason',
    ];

    protected $casts = ['date' => 'date', 'amount' => 'integer', 'cancelled_at' => 'datetime'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'accounting_account_id');
    }
}
