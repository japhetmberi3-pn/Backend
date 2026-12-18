<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** SMS envoyé à un client (trace et protection contre les doublons). */
class SmsMessage extends Model
{
    protected $guarded = ['id'];
}
