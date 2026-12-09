<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['ticket_id', 'author_type', 'author_name', 'body', 'internal'];

    protected $casts = ['internal' => 'boolean', 'created_at' => 'datetime'];
}
