<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Offre d'abonnement : tarif par période, fonctionnalités incluses. */
class SubscriptionPlan extends Model
{
    protected $fillable = ['name', 'description', 'price', 'duration_months', 'features', 'requires_certification', 'active', 'is_default'];

    protected $casts = ['features' => 'array', 'requires_certification' => 'boolean', 'active' => 'boolean', 'is_default' => 'boolean', 'price' => 'integer', 'duration_months' => 'integer'];
}
