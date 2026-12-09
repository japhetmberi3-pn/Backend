<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Abonnement d'une pharmacie à une offre. */
class Subscription extends Model
{
    public const STATUSES = ['active', 'suspended', 'expired', 'cancelled'];

    /** Échéance proche : 15 jours. */
    public const RENEWAL_ALERT_DAYS = 15;

    /** Échéance « proche » (réglable dans Paramètres). */
    public static function alertDays(): int
    {
        return (int) \App\Services\Settings::get('subscription_alert_days', self::RENEWAL_ALERT_DAYS);
    }

    protected $fillable = ['shop_id', 'plan_id', 'status', 'started_at', 'ends_at', 'auto_renew', 'suspension_reason', 'last_reminder_days'];

    protected $casts = ['started_at' => 'date', 'ends_at' => 'date', 'auto_renew' => 'boolean'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class)->latest('paid_at');
    }
}
