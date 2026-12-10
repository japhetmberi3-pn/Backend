<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Compte de trésorerie d'une officine (caisse, banque, Mobile Money…). */
class AccountingAccount extends Model
{
    protected $fillable = ['shop_id', 'name', 'code', 'type', 'method_key', 'opening_balance', 'active'];

    protected $casts = ['opening_balance' => 'integer', 'active' => 'boolean'];
}
