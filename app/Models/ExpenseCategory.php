<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseCategory extends Model
{
    protected $fillable = ['shop_id', 'name', 'code', 'active'];

    protected $casts = ['active' => 'boolean'];
}
