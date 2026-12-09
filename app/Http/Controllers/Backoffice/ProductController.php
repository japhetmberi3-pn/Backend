<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Catalogue (§7) : fiches réglementaires, archivage, contrôle des doublons et des fiches incomplètes.
 * Les corrections de stock (§8) exigent un motif et sont journalisées.
 */
class ProductController extends Controller
{
    private const FIELDS = ['name', 'description', 'price', 'dci', 'dosage', 'form', 'packaging', 'laboratory', 'barcode', 'prescription_required'];

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'shop_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'check' => ['nullable', Rule::in(['incomplete', 'duplicates'])],
            'stock' => ['nullable', Rule::in(['out', 'low'])],
            'prescription' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        $page = Product::with('shop:id,name,account_status')
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('dci', 'like', $like)
                ->orWhere('laboratory', 'like', $like)->orWhere('barcode', 'like', $like)))
            ->when($v['shop_id'] ?? null, fn ($q, $id) => $q->where('shop_id', $id))
            ->when(($v['status'] ?? null) === 'archived', fn ($q) => $q->whereNotNull('archived_at'))
            ->when(($v['status'] ?? null) === 'active', fn ($q) => $q->whereNull('archived_at'))
            ->when(($v['check'] ?? null) === 'incomplete', fn ($q) => $q->where(fn ($w) => $w->whereNull('dci')->orWhereNull('dosage')->orWhereNull('form')->orWhereNull('laboratory')))
            ->when(($v['check'] ?? null) === 'duplicates', fn ($q) => $q->whereRaw(
                '(shop_id, LOWER(TRIM(name))) IN (SELECT shop_id, LOWER(TRIM(name)) FROM products GROUP BY shop_id, LOWER(TRIM(name)) HAVING COUNT(*) > 1)'
            ))
            ->when(($v['stock'] ?? null) === 'out', fn ($q) => $q->where('stock', '<=', 0))
            ->when(($v['stock'] ?? null) === 'low', fn ($q) => $q->whereBetween('stock', [1, \App\Models\StockReport::lowStock()]))
            ->when(isset($v['prescription']), fn ($q) => $q->where('prescription_required', (bool) $v['prescription']))
            ->orderBy('name')->orderBy('id')
            ->paginate($v['per_page'] ?? 25);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($p) => $this->row($p)),
        ]);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['product' => $this->row($product->load('shop:id,name,account_status'))]);
    }

    /** Ajout d'une fiche pour une pharmacie donnée (le produit appartient à son catalogue). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true) + ['shop_id' => ['required', 'integer', 'exists:shops,id'], 'stock' => ['required', 'integer', 'min:0']]);
        $shop = Shop::findOrFail($data['shop_id']);

        $product = Product::create(collect($data)->only([...self::FIELDS, 'stock'])->all() + ['shop_id' => $shop->id, 'user_id' => $shop->user_id]);
        StaffAuditLog::record('product.created', $product, null, collect($data)->except('shop_id')->all());

        return response()->json(['message' => 'Produit ajouté.', 'product' => $this->row($product->load('shop:id,name,account_status'))], 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate($this->rules(false) + [
            'stock' => ['sometimes', 'integer', 'min:0'],
            // Corriger le stock déclaré par une pharmacie : motif obligatoire (§8).
            'reason' => [$request->has('stock') && (int) $request->input('stock') !== (int) $product->stock ? 'required' : 'nullable', 'string', 'min:5', 'max:2000'],
        ], ['reason.required' => 'Une correction de stock doit être justifiée.']);

        $changes = collect($data)->only([...self::FIELDS, 'stock'])->all();
        $old = $product->only(array_keys($changes));
        $product->update($changes);
        StaffAuditLog::record(array_key_exists('stock', $changes) && $old['stock'] != $changes['stock'] ? 'product.stock_corrected' : 'product.updated', $product, $old, $changes, $data['reason'] ?? null);

        return response()->json(['message' => 'Fiche mise à jour.', 'product' => $this->row($product->load('shop:id,name,account_status'))]);
    }

    public function archive(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000'], 'archived' => ['required', 'boolean']]);

        $product->forceFill(['archived_at' => $data['archived'] ? now() : null])->save();
        StaffAuditLog::record($data['archived'] ? 'product.archived' : 'product.unarchived', $product, null, null, $data['reason']);

        return response()->json(['message' => $data['archived'] ? 'Fiche archivée : le produit n’est plus visible sur le site.' : 'Fiche restaurée.', 'product' => $this->row($product->load('shop:id,name,account_status'))]);
    }

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:255'],
            'price' => [$req, 'numeric', 'min:0'],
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
        $missing = collect(['dci' => 'DCI', 'dosage' => 'Dosage', 'form' => 'Forme', 'laboratory' => 'Laboratoire'])
            ->filter(fn ($label, $field) => blank($p->{$field}))->values();

        return [
            ...$p->only(['id', 'name', 'description', 'price', 'stock', 'dci', 'dosage', 'form', 'packaging', 'laboratory', 'barcode', 'prescription_required', 'archived_at', 'image_url', 'created_at', 'updated_at']),
            'shop' => $p->shop?->only(['id', 'name', 'account_status']),
            'missing' => $missing,
        ];
    }
}
