<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tentative de paiement Mobile Money d'une commande. */
class Payment extends Model
{
    public const STATUSES = ['pending' => 'En attente de validation', 'success' => 'Payé', 'failed' => 'Échoué', 'expired' => 'Expiré'];

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'float', 'paid_at' => 'datetime'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
