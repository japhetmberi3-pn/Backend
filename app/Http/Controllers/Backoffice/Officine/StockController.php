<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Models\Backoffice\StaffAuditLog;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Stocks de l'officine (§8) : entrées (avec lot et péremption), sorties, ajustements, inventaires,
 * lots et alertes de péremption. Chaque mouvement est associé à un utilisateur et à une date ;
 * les stocks de deux pharmacies ne sont jamais mélangés (tout est filtré sur la pharmacie vérifiée).
 */
class StockController extends OfficineController
{
    public const TYPES = ['entree' => 'Entrée', 'sortie' => 'Sortie', 'ajustement' => 'Ajustement', 'inventaire' => 'Inventaire', 'retrait_lot' => 'Retrait de lot'];

    public function movements(Request $request): JsonResponse
    {
        $v = $request->validate([
            'product_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:30'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $page = StockMovement::with('product:id,name')->where('shop_id', $this->shopId($request))
            ->when($v['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
            ->when($v['reason'] ?? null, fn ($q, $r) => $q->where('reason', $r))
            ->when($v['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->latest('id')->paginate($v['per_page'] ?? 30);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($m) => [
            'id' => $m->id, 'product' => $m->product?->only(['id', 'name']), 'reason' => $m->reason, 'old_stock' => $m->old_stock,
            'new_stock' => $m->new_stock, 'change' => $m->change, 'note' => $m->note, 'batch_id' => $m->batch_id, 'actor' => $m->actor_name, 'at' => $m->created_at,
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(['entree', 'sortie', 'ajustement', 'inventaire'])],
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:-100000', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
            'lot_number' => ['required_if:type,entree', 'nullable', 'string', 'max:60'],
            'expiry_date' => ['required_if:type,entree', 'nullable', 'date', 'after:today'],
            'supplier' => ['nullable', 'string', 'max:150'],
        ], [
            'lot_number.required_if' => 'Le numéro de lot est obligatoire pour une entrée.',
            'expiry_date.required_if' => 'La date de péremption est obligatoire pour une entrée.',
            'expiry_date.after' => 'Ce lot est déjà périmé : il ne peut pas entrer en stock.',
        ]);
        $type = $data['type'];
        $qty = (int) $data['quantity'];

        if (in_array($type, ['entree', 'sortie'], true) && $qty <= 0) {
            return $this->invalid('quantity', 'La quantité doit être positive.');
        }
        if ($type === 'ajustement' && $qty === 0) {
            return $this->invalid('quantity', 'Un ajustement doit modifier le stock.');
        }
        if ($type === 'inventaire' && $qty < 0) {
            return $this->invalid('quantity', 'La quantité comptée ne peut pas être négative.');
        }
        if (in_array($type, ['sortie', 'ajustement'], true) && mb_strlen(trim($data['note'] ?? '')) < 3) {
            return $this->invalid('note', 'Indiquez le motif de la ' . ($type === 'sortie' ? 'sortie' : 'correction') . '.');
        }

        $result = DB::connection('pharma')->transaction(function () use ($shopId, $data, $type, $qty, $request) {
            // Produit de CETTE pharmacie, verrouillé pendant l'opération.
            $product = Product::where('shop_id', $shopId)->lockForUpdate()->findOrFail($data['product_id']);
            $old = (int) $product->stock;
            $new = match ($type) {
                'entree' => $old + $qty,
                'sortie' => $old - $qty,
                'ajustement' => $old + $qty,
                'inventaire' => $qty,
            };
            if ($new < 0) {
                abort(422, "Stock insuffisant : {$old} en stock.");
            }

            $batch = null;
            if ($type === 'entree') {
                $batch = ProductBatch::create([
                    'shop_id' => $shopId, 'product_id' => $product->id, 'lot_number' => $data['lot_number'], 'expiry_date' => $data['expiry_date'],
                    'quantity' => $qty, 'remaining' => $qty, 'supplier' => $data['supplier'] ?? null, 'received_by' => $request->user()->name,
                ]);
            } elseif ($new < $old) {
                // Sortie : les lots qui périment en premier sortent en premier (FEFO).
                $this->consume($shopId, $product->id, $old - $new);
            }

            Product::$movementContext = ['reason' => $type, 'note' => $data['note'] ?? ($type === 'inventaire' ? 'Comptage physique' : null), 'batch_id' => $batch?->id];
            $product->update(['stock' => $new]);
            Product::$movementContext = null;

            return compact('product', 'old', 'new', 'batch');
        });

        StaffAuditLog::record('officine.stock.' . $type, $result['product'], ['stock' => $result['old']], ['stock' => $result['new']] + ($result['batch'] ? ['lot' => $result['batch']->lot_number] : []), $data['note'] ?? null);

        return response()->json([
            'message' => self::TYPES[$type] . " enregistrée : {$result['old']} → {$result['new']}.",
            'stock' => $result['new'],
        ], 201);
    }

    public function batches(Request $request): JsonResponse
    {
        $v = $request->validate(['status' => ['nullable', Rule::in(['expiring', 'expired', 'in_stock', 'all'])], 'product_id' => ['nullable', 'integer'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100']]);
        $today = now()->toDateString();

        $page = ProductBatch::with('product:id,name')->where('shop_id', $this->shopId($request))
            ->when($v['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
            ->when(($v['status'] ?? 'in_stock') !== 'all', fn ($q) => $q->inStock())
            ->when(($v['status'] ?? null) === 'expiring', fn ($q) => $q->whereBetween('expiry_date', [$today, now()->addDays(ProductBatch::alertDays())->toDateString()]))
            ->when(($v['status'] ?? null) === 'expired', fn ($q) => $q->where('expiry_date', '<', $today))
            ->orderBy('expiry_date')->paginate($v['per_page'] ?? 30);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($b) => [
            ...$b->only(['id', 'lot_number', 'quantity', 'remaining', 'supplier', 'received_by', 'withdrawn_at', 'created_at']),
            'expiry_date' => $b->expiry_date->toDateString(),
            'days_left' => (int) now()->startOfDay()->diffInDays($b->expiry_date, false),
            'status' => $b->status(),
            'product' => $b->product?->only(['id', 'name']),
        ])]);
    }

    /** Retirer un lot (périmé, rappel de lot…) : ses unités restantes sortent du stock. */
    public function withdraw(Request $request, int $shop, int $batch): JsonResponse
    {
        $shopId = $this->shopId($request);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:255']]);

        $model = DB::connection('pharma')->transaction(function () use ($shopId, $batch, $data) {
            $b = ProductBatch::where('shop_id', $shopId)->lockForUpdate()->findOrFail($batch);
            abort_if($b->withdrawn_at, 422, 'Ce lot est déjà retiré.');
            $product = Product::where('shop_id', $shopId)->lockForUpdate()->findOrFail($b->product_id);
            $out = min($b->remaining, (int) $product->stock);

            $b->forceFill(['remaining' => 0, 'withdrawn_at' => now()])->save();
            if ($out > 0) {
                Product::$movementContext = ['reason' => 'retrait_lot', 'note' => "Lot {$b->lot_number} : {$data['note']}", 'batch_id' => $b->id];
                $product->update(['stock' => $product->stock - $out]);
                Product::$movementContext = null;
            }

            return $b;
        });
        StaffAuditLog::record('officine.batch.withdrawn', $model->product, null, ['lot' => $model->lot_number], $data['note']);

        return response()->json(['message' => "Lot {$model->lot_number} retiré du stock."]);
    }

    /** Décompte FEFO des lots (premier périmé, premier sorti). */
    private function consume(int $shopId, int $productId, int $units): void
    {
        foreach (ProductBatch::where('shop_id', $shopId)->where('product_id', $productId)->inStock()->orderBy('expiry_date')->lockForUpdate()->get() as $b) {
            if ($units <= 0) {
                break;
            }
            $take = min($units, $b->remaining);
            $b->decrement('remaining', $take);
            $units -= $take;
        }
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
