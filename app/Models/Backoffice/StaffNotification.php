<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;

/** Notification d'un membre du back-office (cloche). */
class StaffNotification extends Model
{
    protected $connection = 'backoffice';

    protected $fillable = ['staff_user_id', 'type', 'title', 'message', 'url', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}
