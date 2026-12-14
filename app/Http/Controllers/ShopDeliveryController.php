<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Backoffice\DeliveryController;
use Illuminate\Http\Request;

/**
 * Livraisons et transporteurs de MA pharmacie, depuis l'espace pharmacien du site.
 * Mêmes règles que l'espace officine du back-office : ses commandes, ses transporteurs
 * (+ ceux de PharmaConnect, en consultation et attribution).
 */
class ShopDeliveryController extends DeliveryController
{
    protected function scope(Request $request): ?int
    {
        $shop = $request->attributes->get('delivery_shop') ?? $request->user()->shop()->first();
        abort_unless($shop, 404, 'Vous n’avez pas encore de pharmacie.');
        $request->attributes->set('delivery_shop', $shop);

        return (int) $shop->id;
    }
}
