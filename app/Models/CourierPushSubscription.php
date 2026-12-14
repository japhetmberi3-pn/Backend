<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Téléphone d'un livreur abonné aux alertes de nouvelles courses (Web Push). */
class CourierPushSubscription extends Model
{
    protected $fillable = ['courier_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'last_used_at'];

    protected $hidden = ['endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    protected $casts = ['last_used_at' => 'datetime'];
}
