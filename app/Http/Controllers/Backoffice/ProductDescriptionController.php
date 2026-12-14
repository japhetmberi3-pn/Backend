<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\AppContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Descriptions des médicaments affichées sur le site (module « Textes du site », permission contents.manage).
 * Un médicament = même nom + même dosage, dans toutes les pharmacies : la description s'applique à toutes ses fiches.
 * La ligne « Catégorie : … » rangée dans la description est conservée telle quelle.
 */
class ProductDescriptionController extends Controller
{
    private const CATEGORY = 'Catégorie : ';

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'missing' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1']]);
        $like = '%' . addcslashes(trim($v['q'] ?? ''), '%_\\') . '%';

        $rows = Product::whereNull('archived_at')
            ->when(filled($v['q'] ?? null), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('dci', 'like', $like)))
            ->orderBy('name')
            ->get(['id', 'name', 'dosage', 'dci', 'form', 'laboratory', 'description', 'shop_id', 'image'])
            ->groupBy(fn ($p) => mb_strtolower(trim($p->name)) . '|' . mb_strtolower(trim((string) $p->dosage)))
            ->map(function ($group) {
                $first = $group->first();
                // Texte le plus fréquent parmi les fiches (hors ligne « Catégorie »).
                $texts = $group->map(fn ($p) => $this->split($p->description)[1])->filter()->countBy()->sortDesc();

                return [
                    'key' => $first->id,
                    'name' => $first->name, 'dosage' => $first->dosage, 'dci' => $first->dci, 'form' => $first->form, 'laboratory' => $first->laboratory,
                    'description' => $texts->keys()->first() ?? '',
                    'image_url' => $group->first(fn ($p) => filled($p->image))?->image_url,
                    'different' => $texts->count() > 1, // les pharmacies ont écrit des textes différents
                    'products' => $group->count(),
                    'pharmacies' => $group->pluck('shop_id')->filter()->unique()->count(),
                ];
            })
            ->when($request->boolean('missing'), fn ($c) => $c->filter(fn ($r) => $r['description'] === ''))
            ->values();

        $page = (int) ($v['page'] ?? 1);
        $per = 25;

        return response()->json([
            'data' => $rows->slice(($page - 1) * $per, $per)->values(),
            'meta' => ['total' => $rows->count(), 'page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / $per)), 'missing' => $rows->where('description', '')->count()],
        ]);
    }

    /** Remplace la description de toutes les fiches de ce médicament (même nom + dosage). Vide = description automatique. */
    public function update(Request $request): JsonResponse
    {
        $v = $request->validate(['product_id' => ['required', 'integer'], 'description' => ['nullable', 'string', 'max:3000']]);
        $ref = Product::whereNull('archived_at')->findOrFail($v['product_id']);
        $text = trim(strip_tags((string) ($v['description'] ?? '')));

        $products = $this->group($ref);
        $old = $this->split($ref->description)[1];

        DB::connection($ref->getConnectionName())->transaction(function () use ($products, $text) {
            foreach ($products as $p) {
                [$category] = $this->split($p->description);
                $p->forceFill(['description' => implode("\n", array_filter([$category ? self::CATEGORY . $category : null, $text])) ?: null])->saveQuietly();
            }
        });
        StaffAuditLog::record('product.description_updated', $ref, ['description' => $old], ['description' => $text, 'fiches' => $products->count()], null, trim("{$ref->name} {$ref->dosage}"));

        return response()->json([
            'message' => $text === '' ? 'Description retirée : le site affiche la description automatique.' : "Description enregistrée sur {$products->count()} fiche" . ($products->count() > 1 ? 's' : '') . ' : elle apparaît tout de suite sur le site.',
            'products' => $products->count(),
        ]);
    }

    /** Photo (déjà recadrée par le navigateur) posée sur toutes les fiches de ce médicament. */
    public function storeImage(Request $request, int $product): JsonResponse
    {
        $ref = Product::whereNull('archived_at')->findOrFail($product);
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096', 'dimensions:min_width=100,min_height=100,max_width=6000,max_height=6000'],
        ], ['image.dimensions' => 'L’image doit mesurer entre 100 et 6000 pixels de côté.']);

        $disk = Storage::disk('public');
        $source = $request->file('image')->store(AppContext::storageDir('product-images'), 'public');
        $products = $this->group($ref);

        // Une copie par fiche : chaque pharmacie peut ensuite changer ou retirer la sienne sans toucher aux autres.
        foreach ($products as $i => $p) {
            $path = $i === 0 ? $source : AppContext::storageDir('product-images') . '/' . \Illuminate\Support\Str::random(40) . '.' . pathinfo($source, PATHINFO_EXTENSION);
            if ($i > 0) {
                $disk->copy($source, $path);
            }
            $old = $p->image;
            $p->forceFill(['image' => $path])->saveQuietly();
            if ($old && $old !== $path) {
                $disk->delete($old);
            }
        }
        StaffAuditLog::record('product.image_updated', $ref, null, ['fiches' => $products->count()], null, trim("{$ref->name} {$ref->dosage}"));

        return response()->json([
            'message' => "Photo enregistrée sur {$products->count()} fiche" . ($products->count() > 1 ? 's' : '') . ' : elle apparaît tout de suite sur le site.',
            'image_url' => $ref->fresh()->image_url,
        ]);
    }

    public function destroyImage(int $product): JsonResponse
    {
        $ref = Product::whereNull('archived_at')->findOrFail($product);
        $products = $this->group($ref);
        foreach ($products as $p) {
            if ($p->image) {
                Storage::disk('public')->delete($p->image);
                $p->forceFill(['image' => null])->saveQuietly();
            }
        }
        StaffAuditLog::record('product.image_removed', $ref, null, ['fiches' => $products->count()], null, trim("{$ref->name} {$ref->dosage}"));

        return response()->json(['message' => 'Photo retirée de toutes les fiches de ce médicament.']);
    }

    /** Toutes les fiches du même médicament (même nom + même dosage), dans toutes les pharmacies. */
    private function group(Product $ref)
    {
        return Product::whereNull('archived_at')
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($ref->name))])
            ->when(filled($ref->dosage), fn ($q) => $q->whereRaw('LOWER(TRIM(dosage)) = ?', [mb_strtolower(trim($ref->dosage))]), fn ($q) => $q->where(fn ($w) => $w->whereNull('dosage')->orWhere('dosage', '')))
            ->orderBy('id')
            ->get();
    }

    /** [catégorie, texte libre] d'une description. */
    private function split(?string $description): array
    {
        $category = null;
        $lines = [];
        foreach (explode("\n", (string) $description) as $line) {
            if ($category === null && str_starts_with($line, self::CATEGORY)) {
                $category = trim(mb_substr($line, mb_strlen(self::CATEGORY)));
            } else {
                $lines[] = $line;
            }
        }

        return [$category, trim(implode("\n", $lines))];
    }
}
