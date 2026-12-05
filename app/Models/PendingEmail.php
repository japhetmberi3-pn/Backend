<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * E-mail de commande en attente de renvoi.
 */
class PendingEmail extends Model
{
    protected $fillable = [
        'order_id',
        'user_id',
        'audience',
        'attempts',
        'last_error',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
