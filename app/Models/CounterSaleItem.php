<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CounterSaleItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['counter_sale_id', 'product_id', 'name', 'unit_price', 'quantity', 'line_total', 'batches'];

    protected $casts = ['unit_price' => 'integer', 'quantity' => 'integer', 'line_total' => 'integer', 'batches' => 'array'];
}
