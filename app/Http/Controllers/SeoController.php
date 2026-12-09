<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;

/**
 * Pages publiques à déclarer dans le sitemap.xml de PharmaConnect :
 * produits visibles et pharmacies ni suspendues ni refusées.
 * Limité à 45 000 produits (un sitemap accepte 50 000 URL).
 */
class SeoController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'products' => Product::publiclyVisible()->orderByDesc('updated_at')->limit(45000)->get(['id', 'name', 'updated_at']),
            'pharmacies' => Shop::publiclyVisible()->orderByDesc('updated_at')->get(['id', 'name', 'updated_at']),
        ]);
    }
}
