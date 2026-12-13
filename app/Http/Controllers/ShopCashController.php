<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CashRegisterEndpoints;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Caisse de MA pharmacie, depuis l'espace pharmacie du site (le titulaire = propriétaire de la boutique). */
class ShopCashController extends Controller
{
    use CashRegisterEndpoints;

    protected function cashShop(Request $request): Shop
    {
        $shop = $request->attributes->get('cash_shop') ?? $request->user()->shop()->first();
        abort_unless($shop, 404, 'Vous n’avez pas encore de ' . \App\Support\AppContext::shopNoun() . '.');
        $request->attributes->set('cash_shop', $shop);

        return $shop;
    }

    protected function cashActor(Request $request): array
    {
        return ['name' => $request->user()->name, 'via' => 'site'];
    }

    protected function cashAudit(Request $request, string $action, ?Model $target, ?array $new, ?string $reason = null): void
    {
        // Journal d'activité du site : chaque appel est déjà enregistré par le middleware LogActivity.
    }
}
