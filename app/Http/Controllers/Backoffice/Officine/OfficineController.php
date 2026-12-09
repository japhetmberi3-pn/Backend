<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Shop;
use Illuminate\Http\Request;

/**
 * Base des contrôleurs d'officine : la pharmacie vient TOUJOURS du middleware « officine »
 * (accès vérifié), jamais d'un paramètre libre. Toutes les requêtes sont filtrées dessus.
 */
abstract class OfficineController extends Controller
{
    protected function shopId(Request $request): int
    {
        $id = $request->attributes->get('officine_shop_id');
        abort_unless($id, 403);

        return (int) $id;
    }

    protected function shop(Request $request): Shop
    {
        return Shop::findOrFail($this->shopId($request));
    }

    protected function can(Request $request, string $permission): bool
    {
        return $request->user()->canInPharmacy($this->shopId($request), $permission);
    }

    /** Commandes contenant au moins un produit de cette pharmacie. */
    protected function ordersOf(int $shopId)
    {
        return Order::whereHas('items.product', fn ($p) => $p->where('shop_id', $shopId));
    }
}
