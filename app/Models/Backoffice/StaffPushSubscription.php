<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;

/** Navigateur d'un membre du back-office abonné aux alertes (Web Push). */
class StaffPushSubscription extends Model
{
    protected $connection = 'backoffice';

    protected $fillable = ['staff_user_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'device', 'last_used_at'];

    protected $hidden = ['endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    protected $casts = ['last_used_at' => 'datetime'];
}
