<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Navigateur d'un utilisateur abonné aux notifications push (Web Push). */
class PushSubscription extends Model
{
    protected $fillable = ['user_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'device', 'last_used_at'];

    protected $hidden = ['endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    protected $casts = ['last_used_at' => 'datetime'];

    public static function hashOf(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
