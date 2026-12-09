<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Shop;
use App\Notifications\CertificationNotification;
use App\Support\AppContext;
use Throwable;

/**
 * Certification PharmaConnect : une pharmacie est certifiée dès qu'elle a au moins
 * N produits en vente (non archivés, N = pharma.certification_min_products, 50 par défaut).
 * Recalculée à chaque changement du catalogue ; retirée si elle repasse sous le seuil.
 */
class PharmacyCertification
{
    public static function threshold(): int
    {
        // Réglable dans le back-office (Paramètres), sinon .env / configuration.
        return max(1, (int) Settings::get('certification_min_products', (int) config('pharma.certification_min_products', 50)));
    }

    public static function productCount(int $shopId): int
    {
        return Product::where('shop_id', $shopId)->whereNull('archived_at')->count();
    }

    /** Recalcule la certification d'une pharmacie ; renvoie « granted », « revoked » ou null. */
    public static function refresh(?int $shopId): ?string
    {
        if (!$shopId || !AppContext::isPharma()) {
            return null;
        }

        try {
            $shop = Shop::find($shopId);
            if (!$shop) {
                return null;
            }
            $eligible = self::productCount($shopId) >= self::threshold();

            if ($eligible && !$shop->certified_at) {
                $shop->forceFill(['certified_at' => now()])->save();
                // Certification = abonnement : attribué aussitôt sur l'offre de certification.
                $sub = SelfServiceSubscription::grantOnCertification($shop);
                $shop->user?->notify(new CertificationNotification(true, self::threshold(), $sub?->plan?->name));

                return 'granted';
            }
            if (!$eligible && $shop->certified_at) {
                $shop->forceFill(['certified_at' => null])->save();
                $shop->user?->notify(new CertificationNotification(false, self::threshold()));

                return 'revoked';
            }
        } catch (Throwable $e) {
            report($e); // la certification ne doit jamais bloquer une modification du catalogue
        }

        return null;
    }
}
