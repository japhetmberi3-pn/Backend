<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /**
 * Afficher les produits.
 *
 * Admin  : tous les produits.
 * Vendeur : uniquement les produits de sa boutique.
 * Client  : tous les produits.
 *
 * Recherche :
 * ?q=chaussures
 */
public function index(Request $request)
{
    $user = $request->user();

    // Recherche envoyée par le frontend
    $search = self::text($request->query('q'));

    /*
     * Construction de la requête de base.
     */
    $query = Product::with([Product::PUBLIC_USER, 'shop']);

    /*
     * VENDEUR
     * ----------
     * Un vendeur ne voit que les produits de sa boutique.
     */
    if (in_array($user->role, ['vendeur', 'seller'])) {

        $shop = $user->shop;

        if (!$shop) {
            return response()->json([]);
        }

        $query->where('shop_id', $shop->id);
    }

    /*
     * RECHERCHE
     * ----------
     * On recherche dans :
     * - nom du produit
     * - description
     *
     * Exemple :
     * /api/products?q=iphone
     */
    if ($search !== '') {
        $query->where(function ($q) use ($search) {
            $q->where('name', 'like', '%' . $search . '%')
              ->orWhere('description', 'like', '%' . $search . '%');
        });
    }

    /*
     * Résultats les plus récents en premier.
     */
    $products = $query
        ->latest()
        ->get();

    return response()->json($products);
}
    /**
     * Liste publique filtrée et paginée (page « Médicaments » de PharmaConnect).
     *
     * Filtres : q (nom, description), category (+ kw[] : mots-clés de la catégorie, pour les
     * produits pas encore classés), shop_id, min_price, max_price, availability
     * (in_stock | low | out), with_image, sort (price_asc | price_desc | recent | name).
     * Renvoie aussi les pharmacies et la fourchette de prix pour construire les filtres.
     */
    public function browse(Request $request)
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:60'],
            'kw' => ['nullable', 'array', 'max:8'],
            'kw.*' => ['string', 'max:40'],
            'shop_id' => ['nullable', 'integer'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'availability' => ['nullable', 'in:all,in_stock,low,out'],
            'with_image' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:price_asc,price_desc,recent,name'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:48'],
        ]);

        $like = fn (string $s) => '%' . addcslashes($s, '%_\\') . '%';
        $low = \App\Models\StockReport::lowStock();

        $query = Product::with([Product::PUBLIC_USER, 'shop'])->publiclyVisible();

        if ($q = trim($v['q'] ?? '')) {
            $query->where(fn ($w) => $w->where('name', 'like', $like($q))->orWhere('description', 'like', $like($q)));
        }

        if ($category = trim($v['category'] ?? '')) {
            $query->where(function ($w) use ($category, $v, $like) {
                $w->where('description', 'like', addcslashes('Catégorie : ' . $category, '%_\\') . '%');
                foreach ($v['kw'] ?? [] as $kw) {
                    if (trim($kw) !== '') {
                        $w->orWhere('name', 'like', $like(trim($kw)))->orWhere('description', 'like', $like(trim($kw)));
                    }
                }
            });
        }

        if (!empty($v['shop_id'])) {
            $query->where('shop_id', $v['shop_id']);
        }
        if (isset($v['min_price'])) {
            $query->where('price', '>=', $v['min_price']);
        }
        if (isset($v['max_price'])) {
            $query->where('price', '<=', $v['max_price']);
        }

        match ($v['availability'] ?? 'all') {
            'in_stock' => $query->where('stock', '>', 0),
            'low' => $query->whereBetween('stock', [1, $low]),
            'out' => $query->where('stock', '<=', 0),
            default => null,
        };

        if ($request->boolean('with_image')) {
            $query->whereNotNull('image');
        }

        match ($v['sort'] ?? 'recent') {
            'price_asc' => $query->orderBy('price')->orderBy('id'),
            'price_desc' => $query->orderByDesc('price')->orderBy('id'),
            'name' => $query->orderBy('name')->orderBy('id'),
            default => $query->orderByDesc('updated_at')->orderByDesc('id'),
        };

        $page = $query->paginate($v['per_page'] ?? 24)->withQueryString();

        $comparison = self::comparison(collect($page->items()));

        return response()->json([
            'data' => collect($page->items())->map(fn ($p) => $p->setAttribute('comparison', $comparison[self::sameKey($p)] ?? null)),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'facets' => [
                'shops' => \App\Models\Shop::where('account_status', 'active')->whereHas('products', fn ($p) => $p->whereNull('archived_at'))
                    ->withCount(['products' => fn ($p) => $p->whereNull('archived_at')])
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'count' => $s->products_count]),
                'min_price' => (float) Product::min('price'),
                'max_price' => (float) Product::max('price'),
            ],
        ]);
    }

    /** Clé « même médicament » : nom sans casse ni espaces superflus + dosage. */
    private static function sameKey(Product $p): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($p->name))) . '|' . mb_strtolower(trim((string) $p->dosage));
    }

    /** Produits publics qui sont le même médicament que $product (même code-barres, ou même nom et même dosage). */
    private static function sameMedicine(Product $product)
    {
        $name = mb_strtolower(preg_replace('/\s+/u', ' ', trim($product->name)));

        return Product::publiclyVisible()->whereNotNull('shop_id')
            ->where(function ($q) use ($product, $name) {
                $q->where(fn ($w) => $w->whereRaw('LOWER(TRIM(name)) = ?', [$name])
                    ->where(fn ($d) => blank($product->dosage) ? $d->whereNull('dosage')->orWhere('dosage', '') : $d->where('dosage', $product->dosage)));
                if (filled($product->barcode)) {
                    $q->orWhere('barcode', $product->barcode);
                }
            });
    }

    /** Pour une page de résultats : nombre de pharmacies et prix le plus bas de chaque médicament (en stock d'abord). */
    private static function comparison($products): array
    {
        if ($products->isEmpty()) {
            return [];
        }
        $names = $products->map(fn ($p) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($p->name))))->unique()->values()->all();
        $rows = Product::publiclyVisible()->whereNotNull('shop_id')
            ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(name))'), $names)
            ->get(['id', 'name', 'dosage', 'price', 'stock', 'shop_id']);
        $out = [];
        foreach ($rows->groupBy(fn ($p) => self::sameKey($p)) as $key => $group) {
            $inStock = $group->where('stock', '>', 0);
            $out[$key] = [
                'pharmacies' => $group->pluck('shop_id')->unique()->count(),
                'in_stock' => $inStock->pluck('shop_id')->unique()->count(),
                'min_price' => (float) ($inStock->min('price') ?? $group->min('price')),
            ];
        }

        return $out;
    }

    /**
     * Comparer : le même médicament dans toutes les pharmacies (prix, stock, distance, pharmacie certifiée).
     * Tri : en stock d'abord, puis du moins cher au plus cher (ou du plus proche, avec ?sort=distance).
     */
    public function offers(Request $request, Product $product)
    {
        abort_unless(Product::whereKey($product->id)->publiclyVisible()->exists(), 404);
        $v = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'sort' => ['nullable', 'in:price,distance'],
        ]);
        $here = isset($v['lat']) ? [(float) $v['lat'], (float) $v['lng']] : null;

        $offers = self::sameMedicine($product)->with('shop:id,name,description,latitude,longitude,certified_at')->get()
            ->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'dosage' => $p->dosage, 'form' => $p->form, 'price' => (float) $p->price, 'stock' => (int) $p->stock,
                'image_url' => $p->image_url, 'updated_at' => $p->updated_at, 'shop_id' => $p->shop_id,
                'shop' => $p->shop ? [
                    'id' => $p->shop->id, 'name' => $p->shop->name, 'description' => $p->shop->description,
                    'latitude' => $p->shop->latitude, 'longitude' => $p->shop->longitude, 'certified' => $p->shop->certified_at !== null,
                ] : null,
                'distance_km' => $here && $p->shop ? $p->shop->distanceTo(...$here) : null,
            ]);
        $byDistance = ($v['sort'] ?? null) === 'distance' && $here;
        $offers = $offers->sort(function ($a, $b) use ($byDistance) {
            if (($a['stock'] > 0) !== ($b['stock'] > 0)) {
                return $a['stock'] > 0 ? -1 : 1;
            }
            if ($byDistance) {
                return ($a['distance_km'] ?? INF) <=> ($b['distance_km'] ?? INF);
            }

            return $a['price'] <=> $b['price'];
        })->values();
        $inStock = $offers->where('stock', '>', 0);

        return response()->json([
            'offers' => $offers,
            'summary' => [
                'pharmacies' => $offers->pluck('shop_id')->unique()->count(),
                'in_stock' => $inStock->pluck('shop_id')->unique()->count(),
                'min_price' => $inStock->min('price'),
                'max_price' => $inStock->max('price'),
            ],
        ]);
    }

    /** « Vouliez-vous dire… ? » : noms et molécules proches de la saisie (fautes de frappe). */
    public function suggest(Request $request)
    {
        $q = self::text($request->query('q'));

        return response()->json(['suggestions' => mb_strlen($q) > 100 ? [] : \App\Services\SpellingSuggestions::for($q)]);
    }

    public function search(Request $request)
    {
        $query = self::text($request->query('q'));

        if ($query === '') {
            return response()->json([]);
        }

        $products = Product::with([Product::PUBLIC_USER, 'shop'])
            ->publiclyVisible()
            ->where(function ($builder) use ($query) {
                $builder
                    ->where('name', 'like', "%{$query}%")
                    ->orWhere('description', 'like', "%{$query}%");
            })
            ->latest()
            ->get();

        return response()->json($products);
    }
    
    /**
     * Créer un produit.
     *
     * Le vendeur ajoute automatiquement son produit
     * dans sa propre boutique.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'stock' => ['required', 'integer', 'min:0'],
        ]);

        /*
         * Le vendeur doit avoir une boutique.
         */
        if (in_array($user->role, ['vendeur', 'seller'])) {
            $shop = $user->shop;

            if (!$shop) {
                return response()->json([
                    'message' => 'Vous devez créer une boutique avant de créer un produit.',
                ], 422);
            }

            $product = Product::create([
                'user_id' => $user->id,
                'shop_id' => $shop->id,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'price' => $validated['price'],
                'stock' => $validated['stock'],
            ]);

            return response()->json([
                'message' => 'Produit créé avec succès.',
                'product' => $product->load([Product::PUBLIC_USER, 'shop']),
            ], 201);
        }

        /*
         * Admin :
         * on permet la création d'un produit.
         *
         * S'il possède une boutique, on l'associe automatiquement.
         * Sinon shop_id reste null.
         */
        $shopId = $user->shop?->id;

        $product = Product::create([
            'user_id' => $user->id,
            'shop_id' => $shopId,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price' => $validated['price'],
            'stock' => $validated['stock'],
        ]);

        return response()->json([
            'message' => 'Produit créé avec succès.',
            'product' => $product->load([Product::PUBLIC_USER, 'shop']),
        ], 201);
    }

    /**
     * Afficher un produit.
     */
    public function show(Product $product)
    {
        // Produit archivé ou pharmacie suspendue : invisible côté public.
        abort_unless(Product::whereKey($product->id)->publiclyVisible()->exists(), 404);

        return response()->json(
            $product->load([Product::PUBLIC_USER, 'shop'])
        );
    }

    /**
     * Modifier un produit.
     *
     * Admin  : tous les produits.
     * Vendeur : uniquement les produits de sa boutique.
     */
    public function update(
        Request $request,
        Product $product
    ) {
        $user = $request->user();

        /*
         * VENDEUR
         */
        if (in_array($user->role, ['vendeur', 'seller'])) {
            $shop = $user->shop;

            if (!$shop) {
                return response()->json([
                    'message' => 'Vous devez avoir une boutique pour modifier un produit.',
                ], 403);
            }

            if ($product->shop_id !== $shop->id) {
                return response()->json([
                    'message' => 'Vous ne pouvez modifier que les produits de votre boutique.',
                ], 403);
            }
        }

        /*
         * Les champs modifiables sont les mêmes
         * pour admin et vendeur.
         */
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'stock' => ['sometimes', 'required', 'integer', 'min:0'],
        ]);

        $product->update($validated);

        return response()->json([
            'message' => 'Produit modifié avec succès.',
            'product' => $product->load([Product::PUBLIC_USER, 'shop']),
        ]);
    }

    /**
     * Supprimer un produit.
     *
     * Admin  : tous les produits.
     * Vendeur : uniquement les produits de sa boutique.
     */
    public function destroy(
        Request $request,
        Product $product
    ) {
        $user = $request->user();

        /*
         * VENDEUR
         */
        if (in_array($user->role, ['vendeur', 'seller'])) {
            $shop = $user->shop;

            if (!$shop) {
                return response()->json([
                    'message' => 'Vous devez avoir une boutique pour supprimer un produit.',
                ], 403);
            }

            if ($product->shop_id !== $shop->id) {
                return response()->json([
                    'message' => 'Vous ne pouvez supprimer que les produits de votre boutique.',
                ], 403);
            }
        }

        $product->delete();

        return response()->json([
            'message' => 'Produit supprimé avec succès.',
        ]);
    }

    /** Texte de recherche : un paramètre envoyé sous forme de tableau (q[]=…) est ignoré. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
