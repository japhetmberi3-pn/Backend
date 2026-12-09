<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;

/**
 * Abonnement d'une pharmacie, côté pharmacien (consultation seule) et attribution automatique :
 * dès qu'une pharmacie est certifiée (50 produits en vente), elle reçoit un abonnement actif sur l'offre
 * « attribuée à la certification ». Paiement, renouvellement et changement d'offre : gérés par MUZAYA.
 */
class SelfServiceSubscription
{
    /** Ce que voit le pharmacien : certification et abonnement. */
    public static function overview(Shop $shop): array
    {
        $sub = self::current($shop);

        return [
            'certification' => [
                'certified_at' => $shop->certified_at,
                'products_on_sale' => PharmacyCertification::productCount($shop->id),
                'threshold' => PharmacyCertification::threshold(),
            ],
            'subscription' => $sub ? [
                'id' => $sub->id,
                'plan' => $sub->plan->only(['id', 'name', 'description', 'price', 'duration_months', 'features']),
                'status' => $sub->status,
                'suspension_reason' => $sub->suspension_reason,
                'started_at' => $sub->started_at->toDateString(),
                'ends_at' => $sub->ends_at->toDateString(),
                'days_left' => (int) now()->startOfDay()->diffInDays($sub->ends_at, false),
                'payments' => $sub->payments->map(fn ($p) => [
                    'amount' => $p->amount, 'method' => SubscriptionPayment::METHODS[$p->method] ?? $p->method,
                    'period_end' => $p->period_end->toDateString(), 'paid_at' => $p->paid_at,
                ]),
            ] : null,
        ];
    }

    /** Abonnement en cours (actif ou suspendu), sinon le dernier. */
    public static function current(Shop $shop): ?Subscription
    {
        return Subscription::with(['plan', 'payments'])->where('shop_id', $shop->id)
            ->orderByRaw("CASE WHEN status IN ('active','suspended') THEN 0 ELSE 1 END")->latest('id')->first();
    }

    /** Offre attribuée à la certification : celle marquée par MUZAYA, sinon la moins chère proposée. */
    public static function defaultPlan(): ?SubscriptionPlan
    {
        return SubscriptionPlan::where('active', true)->orderByDesc('is_default')->orderBy('price')->first();
    }

    /**
     * Attribue l'abonnement de certification à une pharmacie certifiée qui n'a JAMAIS eu d'abonnement
     * (un abonnement résilié ou expiré par MUZAYA n'est pas recréé). Renvoie l'abonnement créé.
     */
    public static function grantOnCertification(Shop $shop): ?Subscription
    {
        if (!$shop->certified_at || Subscription::where('shop_id', $shop->id)->exists()) {
            return null;
        }
        $plan = self::defaultPlan();
        if (!$plan) {
            return null; // aucune offre encore créée : rattrapé par certifications:refresh
        }
        $start = now()->startOfDay();

        return Subscription::create([
            'shop_id' => $shop->id, 'plan_id' => $plan->id, 'status' => 'active',
            'started_at' => $start, 'ends_at' => $start->copy()->addMonthsNoOverflow($plan->duration_months),
        ]);
    }
}
