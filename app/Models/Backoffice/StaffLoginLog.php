<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;

/** Historique des connexions au back-office (réussies ou non). */
class StaffLoginLog extends Model
{
    protected $connection = 'backoffice';

    public const UPDATED_AT = null;

    protected $fillable = ['staff_user_id', 'email', 'success', 'reason', 'ip', 'user_agent'];

    protected $casts = ['success' => 'boolean', 'created_at' => 'datetime'];
}
