<?php

namespace App\Http\Controllers;

use App\Services\SelfServiceSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Abonnement de SA pharmacie, côté site PharmaConnect : consultation (géré par MUZAYA). */
class ShopSubscriptionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $shop = $request->user()->shop()->first();
        abort_unless($shop, 404, 'Vous n’avez pas encore de pharmacie.');

        return response()->json(SelfServiceSubscription::overview($shop));
    }
}
