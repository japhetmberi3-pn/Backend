<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Paiement d'un abonnement (espèces, Airtel Money, MTN MoMo, virement), enregistré par MUZAYA. */
class SubscriptionPayment extends Model
{
    public const METHODS = ['especes' => 'Espèces', 'airtel_money' => 'Airtel Money', 'mtn_momo' => 'MTN Mobile Money', 'virement' => 'Virement'];

    /** Moyens que le pharmacien peut utiliser lui-même. */
    public const SELF_SERVICE = ['mtn_momo', 'airtel_money'];

    protected $fillable = ['subscription_id', 'amount', 'method', 'reference', 'period_start', 'period_end', 'recorded_by', 'declared', 'payer_phone', 'verified_at', 'verified_by', 'rejected_at', 'rejection_reason', 'paid_at'];

    protected $casts = ['period_start' => 'date', 'period_end' => 'date', 'paid_at' => 'datetime', 'verified_at' => 'datetime', 'rejected_at' => 'datetime', 'declared' => 'boolean', 'amount' => 'integer'];

    public function subscription(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** « à vérifier », « vérifié », « refusé » (un paiement saisi par MUZAYA est vérifié d'office). */
    public function state(): string
    {
        return match (true) {
            $this->rejected_at !== null => 'rejected',
            $this->declared && $this->verified_at === null => 'to_verify',
            default => 'verified',
        };
    }
}
