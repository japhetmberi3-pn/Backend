<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingSetting extends Model
{
    protected $fillable = ['shop_id', 'fiscal_year_start_month', 'locked_until', 'reference_required_above'];

    protected $casts = ['fiscal_year_start_month' => 'integer', 'locked_until' => 'date', 'reference_required_above' => 'integer'];
}
