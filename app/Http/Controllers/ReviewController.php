<?php

namespace App\Http\Controllers;

use App\Models\Review;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /**
     * Afficher les avis d'un produit.
     */
    public function index(Product $product): JsonResponse
    {
        $reviews = Review::with('user:id,name')
            ->where('product_id', $product->id)
            ->latest()
            ->get();

        $average = Review::where('product_id', $product->id)
            ->avg('rating');

        return response()->json([
            'reviews' => $reviews,
            'average' => round($average ?? 0, 1),
            'count' => $reviews->count(),
        ]);
    }

    /**
     * Ajouter un avis à un produit.
     */
    public function store(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $existingReview = Review::where('user_id', $request->user()->id)
            ->where('product_id', $product->id)
            ->exists();

        if ($existingReview) {
            return response()->json([
                'message' => 'Vous avez déjà donné un avis sur ce produit.',
            ], 422);
        }

        $review = Review::create([
            'user_id' => $request->user()->id,
            'product_id' => $product->id,
            'rating' => $validated['rating'],
            'comment' => $validated['comment'] ?? null,
        ]);

        $review->load('user:id,name');

        return response()->json([
            'message' => 'Votre avis a été ajouté avec succès.',
            'review' => $review,
        ], 201);
    }

    /**
     * Avis visibles selon le rôle :
     * - admin : tous les avis ;
     * - vendeur : les avis sur les produits de sa pharmacie ;
     * - client : les avis qu'il a écrits.
     * Filtres : ?rating=1..5, ?q=texte (produit, auteur, commentaire).
     */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $scope = Review::query();

        if (in_array($user->role, ['vendeur', 'seller'], true)) {
            $scope->whereHas('product.shop', fn ($q) => $q->where('user_id', $user->id));
        } elseif ($user->role !== 'admin') {
            $scope->where('user_id', $user->id);
        }

        // Statistiques sur tout le périmètre (avant filtres).
        $distribution = (clone $scope)
            ->selectRaw('rating, count(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $stats = [
            'count' => (clone $scope)->count(),
            'average' => round((float) (clone $scope)->avg('rating'), 1),
            'distribution' => collect(range(5, 1))->mapWithKeys(fn ($r) => [$r => (int) ($distribution[$r] ?? 0)]),
        ];

        $query = (clone $scope)
            ->with(['user:id,name', 'product:id,name,shop_id', 'product.shop:id,name'])
            ->latest('id');

        if (!empty($validated['rating'])) {
            $query->where('rating', $validated['rating']);
        }

        if (!empty($validated['q'])) {
            $search = $validated['q'];
            $query->where(fn ($q) => $q
                ->where('comment', 'like', "%{$search}%")
                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%"))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")));
        }

        return response()->json([
            'stats' => $stats,
            'reviews' => $query->limit(200)->get(),
        ]);
    }

    /**
     * Supprimer un avis : son auteur ou un admin (modération).
     */
    public function destroy(Request $request, Review $review): JsonResponse
    {
        $user = $request->user();

        if ($user->role !== 'admin' && $review->user_id !== $user->id) {
            return response()->json(['message' => 'Accès interdit.'], 403);
        }

        $review->delete();

        return response()->json(['message' => 'Avis supprimé.']);
    }
}
