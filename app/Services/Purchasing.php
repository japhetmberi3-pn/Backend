<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\PurchaseDelivery;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approvisionnements (§9) : bons de commande, réceptions qui alimentent le stock (lot + péremption)
 * et règlements de factures qui deviennent des dépenses en comptabilité. Toujours limité à une pharmacie.
 */
class Purchasing
{
    public const PURCHASE_CATEGORY = 'Achats de médicaments et produits';

    /** Référence suivante de la pharmacie : BC-2026-0001. */
    public static function nextReference(int $shopId): string
    {
        $prefix = 'BC-' . now()->format('Y') . '-';
        $last = PurchaseOrder::where('shop_id', $shopId)->where('reference', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('reference')->value('reference');
        $n = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Lignes d'une commande : produits de CETTE pharmacie, sans doublon.
     * @param array<int, array{product_id:int, quantity:int, unit_cost:int}> $items
     */
    public static function checkItems(int $shopId, array $items): array
    {
        $ids = array_map(fn ($i) => (int) $i['product_id'], $items);
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['items' => 'Un même produit apparaît deux fois : regroupez les quantités sur une seule ligne.']);
        }
        $known = Product::where('shop_id', $shopId)->whereIn('id', $ids)->pluck('id')->all();
        foreach ($items as $k => $i) {
            if (!in_array((int) $i['product_id'], $known, true)) {
                throw ValidationException::withMessages(["items.$k.product_id" => 'Ce produit n’appartient pas à cette officine.']);
            }
        }

        return array_map(fn ($i) => ['product_id' => (int) $i['product_id'], 'quantity' => (int) $i['quantity'], 'unit_cost' => (int) $i['unit_cost']], $items);
    }

    public static function total(array $items): int
    {
        return array_sum(array_map(fn ($i) => $i['quantity'] * $i['unit_cost'], $items));
    }

    /**
     * Réception (complète ou partielle) : chaque ligne crée un lot et une entrée de stock.
     * @param array<int, array{item_id:int, quantity:int, lot_number:string, expiry_date:string}> $lines
     */
    public static function receive(PurchaseOrder $order, array $lines, array $meta, string $actor): PurchaseDelivery
    {
        return DB::connection('pharma')->transaction(function () use ($order, $lines, $meta, $actor) {
            $order = PurchaseOrder::lockForUpdate()->with('supplier')->findOrFail($order->id);
            if (!in_array($order->status, ['ordered', 'partial'], true)) {
                throw ValidationException::withMessages(['items' => 'Seule une commande envoyée au fournisseur peut être réceptionnée.']);
            }
            $items = $order->items()->lockForUpdate()->get()->keyBy('id');
            $wanted = [];
            foreach ($lines as $k => $l) {
                $item = $items->get((int) $l['item_id']);
                if (!$item) {
                    throw ValidationException::withMessages(["items.$k.item_id" => 'Cette ligne n’appartient pas à la commande.']);
                }
                $wanted[$item->id] = ($wanted[$item->id] ?? 0) + (int) $l['quantity'];
                $left = $item->quantity - $item->received_quantity;
                if ($wanted[$item->id] > $left) {
                    throw ValidationException::withMessages(["items.$k.quantity" => "Plus que la quantité restant à recevoir ({$left})."]);
                }
            }

            $delivery = PurchaseDelivery::create([
                'purchase_order_id' => $order->id, 'shop_id' => $order->shop_id, 'delivered_at' => $meta['delivered_at'] ?? today()->toDateString(),
                'delivery_note' => $meta['delivery_note'] ?? null, 'note' => $meta['note'] ?? null, 'received_by' => $actor,
            ]);

            foreach ($lines as $l) {
                $item = $items->get((int) $l['item_id']);
                $qty = (int) $l['quantity'];
                $product = Product::where('shop_id', $order->shop_id)->lockForUpdate()->findOrFail($item->product_id);
                $batch = ProductBatch::create([
                    'shop_id' => $order->shop_id, 'product_id' => $product->id, 'lot_number' => $l['lot_number'], 'expiry_date' => $l['expiry_date'],
                    'quantity' => $qty, 'remaining' => $qty, 'supplier' => $order->supplier?->name, 'received_by' => $actor,
                ]);
                Product::$movementContext = ['reason' => 'entree', 'note' => "Réception {$order->reference}" . ($order->supplier ? ' · ' . $order->supplier->name : ''), 'batch_id' => $batch->id];
                $product->update(['stock' => (int) $product->stock + $qty]);
                Product::$movementContext = null;

                $item->increment('received_quantity', $qty);
                $delivery->items()->create(['purchase_order_item_id' => $item->id, 'quantity' => $qty, 'lot_number' => $l['lot_number'], 'expiry_date' => $l['expiry_date'], 'batch_id' => $batch->id]);
            }

            $complete = $order->items()->get()->every(fn ($i) => $i->received_quantity >= $i->quantity);
            $order->update(['status' => $complete ? 'received' : 'partial', 'received_at' => $complete ? now() : null]);

            return $delivery->load('items');
        });
    }

    /** Règlement d'une facture : dépense « Achats » en comptabilité, sur le compte de trésorerie choisi. */
    public static function pay(SupplierInvoice $invoice, array $data, string $actor): SupplierInvoicePayment
    {
        $settings = Accounting::setup($invoice->shop_id);
        if (Accounting::isLocked($invoice->shop_id, $data['date'])) {
            throw ValidationException::withMessages(['date' => 'La période est clôturée jusqu’au ' . $settings->locked_until->format('d/m/Y') . ' : choisissez une date plus récente.']);
        }

        return DB::connection('pharma')->transaction(function () use ($invoice, $data, $actor) {
            $invoice = SupplierInvoice::lockForUpdate()->with('supplier')->findOrFail($invoice->id);
            if (!in_array($invoice->status, ['unpaid', 'partial'], true)) {
                throw ValidationException::withMessages(['amount' => 'Cette facture n’est plus à payer.']);
            }
            $left = $invoice->amount - $invoice->paid_amount;
            if ((int) $data['amount'] > $left) {
                throw ValidationException::withMessages(['amount' => 'Le montant dépasse le reste à payer (' . number_format($left, 0, ',', ' ') . ' FCFA).']);
            }

            $category = ExpenseCategory::firstOrCreate(['shop_id' => $invoice->shop_id, 'name' => self::PURCHASE_CATEGORY], ['code' => '601']);
            $expense = Expense::create([
                'shop_id' => $invoice->shop_id, 'date' => $data['date'], 'expense_category_id' => $category->id, 'accounting_account_id' => $data['accounting_account_id'],
                'label' => 'Facture ' . $invoice->number . ' · ' . ($invoice->supplier?->name ?? 'Fournisseur'), 'amount' => (int) $data['amount'],
                'supplier' => mb_substr((string) $invoice->supplier?->name, 0, 120), 'reference' => mb_substr($invoice->number, 0, 60),
                'note' => 'Règlement de facture fournisseur', 'recorded_by' => $actor,
            ]);
            $payment = $invoice->payments()->create(['date' => $data['date'], 'amount' => (int) $data['amount'], 'accounting_account_id' => $data['accounting_account_id'], 'expense_id' => $expense->id, 'recorded_by' => $actor]);

            $paid = $invoice->paid_amount + (int) $data['amount'];
            $invoice->update(['paid_amount' => $paid, 'status' => $paid >= $invoice->amount ? 'paid' : 'partial']);

            return $payment;
        });
    }
}
