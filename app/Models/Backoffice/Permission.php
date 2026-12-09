<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    protected $connection = 'backoffice';

    public $timestamps = false;

    protected $fillable = ['slug', 'scope', 'label', 'group'];
}
