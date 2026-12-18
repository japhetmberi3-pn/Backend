<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ordonnance d'une commande : le chemin du fichier n'est jamais renvoyé. */
class OrderPrescription extends Model
{
    public const STATUSES = ['pending' => 'À vérifier', 'accepted' => 'Acceptée', 'rejected' => 'Refusée'];

    protected $guarded = ['id'];

    protected $hidden = ['path'];

    protected $casts = ['reviewed_at' => 'datetime', 'purged_at' => 'datetime'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function summary(): array
    {
        return [...$this->only(['status', 'rejection_reason', 'reviewed_at', 'created_at', 'mime']), 'available' => $this->path !== null];
    }
}
