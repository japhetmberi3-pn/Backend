<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Http\Controllers\Backoffice\DeliveryController as Base;
use Illuminate\Http\Request;

/** Livraisons de l'officine : ses commandes, ses livreurs (et ceux de PharmaConnect). */
class DeliveryController extends Base
{
    protected function scope(Request $request): ?int
    {
        $id = $request->attributes->get('officine_shop_id');
        abort_unless($id, 403);

        return (int) $id;
    }
}
