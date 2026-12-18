<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\PromoCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Panier : le client essaie un code promo avant de commander (la commande le revérifie). */
class PromoCodeController extends Controller
{
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'promo_code' => ['required', 'string', 'max:40'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);
        $products = Product::publiclyVisible()->whereIn('id', collect($data['items'])->pluck('product_id'))->get(['id', 'price', 'shop_id'])->keyBy('id');
        $subtotal = collect($data['items'])->sum(fn ($i) => (float) ($products[$i['product_id']]->price ?? 0) * $i['quantity']);
        [$promo, $discount] = PromoCode::check($data['promo_code'], $request->user(), $subtotal, $products->first()?->shop_id);

        return response()->json(['code' => $promo->code, 'label' => $promo->label, 'discount' => $discount]);
    }
}
