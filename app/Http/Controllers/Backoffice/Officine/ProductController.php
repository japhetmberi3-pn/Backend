<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Models\Backoffice\StaffAuditLog;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Produits de l'officine (§7). Un produit n'est mis en vente qu'avec une fiche réglementaire
 * complète (DCI, dosage, forme, laboratoire) ; le stock ne change que par des mouvements (§8).
 */
class ProductController extends OfficineController
{
    private const FIELDS = ['name', 'description', 'price', 'dci', 'dosage', 'form', 'packaging', 'laboratory', 'barcode', 'prescription_required'];
    private const REGULATORY = ['dci' => 'DCI', 'dosage' => 'Dosage', 'form' => 'Forme', 'laboratory' => 'Laboratoire'];

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'stock' => ['nullable', Rule::in(['out', 'low'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        $page = Product::where('shop_id', $this->shopId($request))
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('dci', 'like', $like)->orWhere('barcode', 'like', $like)->orWhere('laboratory', 'like', $like)))
            ->when(($v['status'] ?? null) === 'archived', fn ($q) => $q->whereNotNull('archived_at'))
            ->when(($v['status'] ?? null) === 'active', fn ($q) => $q->whereNull('archived_at'))
            ->when(($v['stock'] ?? null) === 'out', fn ($q) => $q->where('stock', '<=', 0))
            ->when(($v['stock'] ?? null) === 'low', fn ($q) => $q->whereBetween('stock', [1, \App\Models\StockReport::lowStock()]))
            ->orderBy('name')->orderBy('id')->paginate($v['per_page'] ?? 25);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($p) => $this->row($p))]);
    }

    public function store(Request $request): JsonResponse
    {
        $shop = $this->shop($request);
        $data = $request->validate($this->rules(true));

        $product = new Product(collect($data)->only(self::FIELDS)->all());
        $product->forceFill(['shop_id' => $shop->id, 'user_id' => $shop->user_id, 'stock' => 0]);
        // Fiche incomplète : enregistrée hors vente (§7).
        if ($this->missing($product)) {
            $product->archived_at = now();
        }
        $product->save();
        StaffAuditLog::record('officine.product.created', $product, null, collect($data)->only(self::FIELDS)->all());

        return response()->json([
            'message' => $product->archived_at ? 'Produit enregistré hors vente : complétez la fiche réglementaire pour le publier.' : 'Produit ajouté. Enregistrez une entrée de stock pour le rendre disponible.',
            'product' => $this->row($product),
        ], 201);
    }

    public function update(Request $request, int $shop, int $product): JsonResponse
    {
        $model = $this->find($request, $product);
        $data = $request->validate($this->rules(false));

        $changes = collect($data)->only(self::FIELDS)->all();
        $old = $model->only(array_keys($changes));
        $model->fill($changes);
        // Une fiche en vente qui devient incomplète est retirée de la vente.
        $withdrawn = !$model->archived_at && $this->missing($model);
        if ($withdrawn) {
            $model->archived_at = now();
        }
        $model->save();
        StaffAuditLog::record('officine.product.updated', $model, $old, $changes);

        return response()->json(['message' => $withdrawn ? 'Fiche incomplète : produit retiré de la vente.' : 'Fiche mise à jour.', 'product' => $this->row($model)]);
    }

    /** Mettre en vente (fiche complète exigée) ou archiver. */
    public function publish(Request $request, int $shop, int $product): JsonResponse
    {
        $model = $this->find($request, $product);
        $data = $request->validate(['on_sale' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500']]);

        if ($data['on_sale'] && ($missing = $this->missing($model))) {
            return response()->json(['message' => 'Fiche réglementaire incomplète : ' . implode(', ', $missing) . '.'], 422);
        }
        $model->forceFill(['archived_at' => $data['on_sale'] ? null : now()])->save();
        StaffAuditLog::record($data['on_sale'] ? 'officine.product.published' : 'officine.product.archived', $model, null, null, $data['reason'] ?? null);

        return response()->json(['message' => $data['on_sale'] ? 'Produit mis en vente.' : 'Produit archivé : il n’est plus visible sur PharmaConnect.', 'product' => $this->row($model)]);
    }

    /** Produit de CETTE pharmacie uniquement (sinon 404 : rien n'est révélé). */
    private function find(Request $request, int $id): Product
    {
        return Product::where('shop_id', $this->shopId($request))->findOrFail($id);
    }

    private function missing(Product $p): array
    {
        return collect(self::REGULATORY)->filter(fn ($label, $field) => blank($p->{$field}))->values()->all();
    }

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:255'],
            'price' => [$req, 'numeric', 'min:0', 'max:100000000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'dci' => ['sometimes', 'nullable', 'string', 'max:150'],
            'dosage' => ['sometimes', 'nullable', 'string', 'max:60'],
            'form' => ['sometimes', 'nullable', 'string', 'max:60'],
            'packaging' => ['sometimes', 'nullable', 'string', 'max:100'],
            'laboratory' => ['sometimes', 'nullable', 'string', 'max:120'],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[0-9A-Za-z-]+$/'],
            'prescription_required' => ['sometimes', 'boolean'],
        ];
    }

    private function row(Product $p): array
    {
        return [
            ...$p->only(['id', 'name', 'description', 'price', 'stock', 'dci', 'dosage', 'form', 'packaging', 'laboratory', 'barcode', 'prescription_required', 'archived_at', 'image_url', 'updated_at']),
            'missing' => $this->missing($p),
        ];
    }
}
