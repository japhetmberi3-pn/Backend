<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Support\AppContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Photo d'un produit : la pharmacie propriétaire (ou l'admin) la choisit ou la retire.
 */
class ProductImageController extends Controller
{
    public function store(Request $request, Product $product): JsonResponse
    {
        if ($denied = $this->deny($request, $product)) {
            return $denied;
        }

        // « image » refuse le SVG (qui peut contenir du script) ; 4 Mo maximum.
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096', 'dimensions:min_width=100,min_height=100,max_width=6000,max_height=6000'],
        ], [
            'image.dimensions' => 'L’image doit mesurer entre 100 et 6000 pixels de côté.',
        ]);

        $old = $product->image;
        $path = $request->file('image')->store(AppContext::storageDir('product-images'), 'public');
        $product->update(['image' => $path]);

        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return response()->json([
            'message' => 'Photo du produit enregistrée.',
            'product' => $product->fresh()->load([Product::PUBLIC_USER, 'shop']),
        ]);
    }

    public function destroy(Request $request, Product $product): JsonResponse
    {
        if ($denied = $this->deny($request, $product)) {
            return $denied;
        }

        if ($product->image) {
            Storage::disk('public')->delete($product->image);
            $product->update(['image' => null]);
        }

        return response()->json([
            'message' => 'Photo du produit retirée.',
            'product' => $product->fresh()->load([Product::PUBLIC_USER, 'shop']),
        ]);
    }

    /** Admin : tous les produits ; pharmacie : seulement ceux de sa boutique. */
    private function deny(Request $request, Product $product): ?JsonResponse
    {
        $user = $request->user();

        if ($user->role === 'admin') {
            return null;
        }

        if (in_array($user->role, ['vendeur', 'seller']) && $user->shop && $product->shop_id === $user->shop->id) {
            return null;
        }

        return response()->json(['message' => 'Vous ne pouvez modifier que les produits de votre pharmacie.'], 403);
    }
}
