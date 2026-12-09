<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Services\PharmacyCertification;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Recalcule la certification de toutes les pharmacies (mise en place, contrôle quotidien). */
class RefreshCertifications extends Command
{
    protected $signature = 'certifications:refresh';

    protected $description = 'Recalcule la certification (seuil de produits en vente) et attribue l’abonnement aux pharmacies certifiées';

    public function handle(): int
    {
        AppContext::use(AppContext::PHARMA);
        $result = ['granted' => 0, 'revoked' => 0, 'subscriptions' => 0];

        foreach (Shop::pluck('id') as $id) {
            if ($change = PharmacyCertification::refresh($id)) {
                $result[$change]++;
            }
        }
        // Pharmacies déjà certifiées sans abonnement (ex. certifiées avant la création des offres).
        foreach (Shop::whereNotNull('certified_at')->get() as $shop) {
            if (\App\Services\SelfServiceSubscription::grantOnCertification($shop)) {
                $result['subscriptions']++;
            }
        }
        $this->info("Seuil : " . PharmacyCertification::threshold() . " produits · certifiées : {$result['granted']} · retirées : {$result['revoked']} · total certifiées : " . Shop::whereNotNull('certified_at')->count());

        return self::SUCCESS;
    }
}
