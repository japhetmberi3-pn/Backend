<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Entrée ou sortie d'espèces hors vente (appoint, dépense, dépôt en banque…). */
class CashMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'cash_session_id', 'type', 'amount', 'reason', 'actor_name'];

    protected $casts = ['amount' => 'integer'];
}
