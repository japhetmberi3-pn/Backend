<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Models\Backoffice\StaffAuditLog;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Services\Accounting;
use App\Services\Purchasing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fournisseurs et approvisionnements de l'officine (§9) : fournisseurs, commandes fournisseurs,
 * livraisons (réceptions avec lot et péremption → stock), factures et règlements (→ comptabilité).
 */
class PurchasingController extends OfficineController
{
    // ───── Synthèse ─────

    public function summary(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $open = SupplierInvoice::where('shop_id', $shopId)->whereIn('status', ['unpaid', 'partial']);

        return response()->json([
            'suppliers' => Supplier::where('shop_id', $shopId)->where('active', true)->count(),
            'orders_draft' => PurchaseOrder::where('shop_id', $shopId)->where('status', 'draft')->count(),
            'orders_waiting' => PurchaseOrder::where('shop_id', $shopId)->whereIn('status', ['ordered', 'partial'])->count(),
            'orders_late' => PurchaseOrder::where('shop_id', $shopId)->whereIn('status', ['ordered', 'partial'])->whereDate('expected_at', '<', today())->count(),
            'to_pay' => (int) (clone $open)->sum(DB::raw('amount - paid_amount')),
            'overdue' => (int) (clone $open)->whereDate('due_date', '<', today())->sum(DB::raw('amount - paid_amount')),
            'overdue_count' => (clone $open)->whereDate('due_date', '<', today())->count(),
            'purchased_month' => (int) PurchaseOrder::where('shop_id', $shopId)->whereNotIn('status', ['draft', 'cancelled'])->where('ordered_at', '>=', now()->startOfMonth())->sum('total'),
        ]);
    }

    // ───── Fournisseurs ─────

    public function suppliers(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $v = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'active' => ['nullable', Rule::in(['0', '1', 'all'])]]);
        $active = $v['active'] ?? '1';

        $rows = Supplier::where('shop_id', $shopId)
            ->when($active !== 'all', fn ($q) => $q->where('active', $active === '1'))
            ->when($v['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('name', 'like', '%' . addcslashes($t, '%_\\') . '%')->orWhere('contact_name', 'like', '%' . addcslashes($t, '%_\\') . '%')->orWhere('phone', 'like', '%' . addcslashes($t, '%_\\') . '%')))
            ->withCount(['orders as orders_count' => fn ($q) => $q->where('status', '!=', 'cancelled')])
            ->withSum(['orders as purchased' => fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled'])], 'total')
            ->withSum(['invoices as invoiced' => fn ($q) => $q->whereIn('status', ['unpaid', 'partial'])], 'amount')
            ->withSum(['invoices as paid_on_open' => fn ($q) => $q->whereIn('status', ['unpaid', 'partial'])], 'paid_amount')
            ->orderBy('name')->get()
            ->map(fn ($s) => [...$s->only(['id', 'name', 'contact_name', 'phone', 'email', 'address', 'payment_terms_days', 'notes', 'active', 'orders_count']),
                'purchased' => (int) $s->purchased, 'balance' => (int) $s->invoiced - (int) $s->paid_on_open]);

        return response()->json(['suppliers' => $rows]);
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $data = $this->supplierRules($request, $shopId);
        $supplier = Supplier::create($data + ['shop_id' => $shopId]);
        StaffAuditLog::record('officine.supplier.created', $supplier, null, $supplier->only(['name', 'phone']));

        return response()->json(['message' => 'Fournisseur ajouté.', 'supplier' => $supplier], 201);
    }

    public function updateSupplier(Request $request, int $shop, int $supplier): JsonResponse
    {
        $shopId = $this->shopId($request);
        $model = Supplier::where('shop_id', $shopId)->findOrFail($supplier);
        $data = $this->supplierRules($request, $shopId, $model->id);
        $old = $model->only(array_keys($data));
        $model->update($data);
        StaffAuditLog::record('officine.supplier.updated', $model, $old, $model->only(array_keys($data)));

        return response()->json(['message' => 'Fournisseur mis à jour.', 'supplier' => $model]);
    }

    private function supplierRules(Request $request, int $shopId, ?int $ignore = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150', Rule::unique('pharma.suppliers', 'name')->where('shop_id', $shopId)->ignore($ignore)],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +().-]+$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:500'],
            'active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'Ce fournisseur existe déjà dans cette officine.', 'phone.regex' => 'Numéro de téléphone invalide.']);
    }

    // ───── Commandes fournisseurs ─────

    public function orders(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $v = $request->validate([
            'status' => ['nullable', Rule::in(array_merge(array_keys(PurchaseOrder::STATUSES), ['open']))],
            'supplier_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $page = PurchaseOrder::where('shop_id', $shopId)->with('supplier:id,name')->withCount('items')
            ->when($v['status'] ?? null, fn ($q, $s) => $s === 'open' ? $q->whereIn('status', ['draft', 'ordered', 'partial']) : $q->where('status', $s))
            ->when($v['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($v['q'] ?? null, fn ($q, $t) => $q->where('reference', 'like', '%' . addcslashes($t, '%_\\') . '%'))
            ->latest('id')->paginate($v['per_page'] ?? 30);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($o) => [
            ...$o->only(['id', 'reference', 'status', 'total', 'created_by', 'items_count', 'notes']),
            'expected_at' => $o->expected_at?->toDateString(), 'ordered_at' => $o->ordered_at, 'received_at' => $o->received_at, 'created_at' => $o->created_at,
            'late' => in_array($o->status, ['ordered', 'partial'], true) && $o->expected_at?->lt(today()),
            'supplier' => $o->supplier?->only(['id', 'name']),
        ])]);
    }

    public function showOrder(Request $request, int $shop, int $order): JsonResponse
    {
        $o = PurchaseOrder::where('shop_id', $this->shopId($request))
            ->with(['supplier', 'items.product:id,name,stock', 'deliveries.items', 'invoices'])->findOrFail($order);

        return response()->json(['order' => [
            ...$o->only(['id', 'reference', 'status', 'total', 'notes', 'created_by', 'cancel_reason']),
            'expected_at' => $o->expected_at?->toDateString(), 'ordered_at' => $o->ordered_at, 'received_at' => $o->received_at, 'cancelled_at' => $o->cancelled_at, 'created_at' => $o->created_at,
            'supplier' => $o->supplier?->only(['id', 'name', 'phone', 'email', 'contact_name']),
            'items' => $o->items->map(fn ($i) => [...$i->only(['id', 'product_id', 'quantity', 'received_quantity', 'unit_cost']), 'product' => $i->product?->only(['id', 'name', 'stock'])]),
            'deliveries' => $o->deliveries->map(fn ($d) => [...$d->only(['id', 'delivery_note', 'note', 'received_by']), 'delivered_at' => $d->delivered_at->toDateString(),
                'items' => $d->items->map(fn ($i) => [...$i->only(['purchase_order_item_id', 'quantity', 'lot_number']), 'expiry_date' => $i->expiry_date->toDateString()])]),
            'invoices' => $o->invoices->map(fn ($i) => $i->only(['id', 'number', 'amount', 'paid_amount', 'status'])),
        ]]);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $data = $this->orderRules($request, $shopId);
        $items = Purchasing::checkItems($shopId, $data['items']);
        $send = (bool) ($data['send'] ?? false);

        $order = DB::connection('pharma')->transaction(function () use ($shopId, $data, $items, $send, $request) {
            $order = PurchaseOrder::create([
                'shop_id' => $shopId, 'supplier_id' => $data['supplier_id'], 'reference' => Purchasing::nextReference($shopId),
                'status' => $send ? 'ordered' : 'draft', 'ordered_at' => $send ? now() : null, 'expected_at' => $data['expected_at'] ?? null,
                'notes' => $data['notes'] ?? null, 'total' => Purchasing::total($items), 'created_by' => $request->user()->name,
            ]);
            $order->items()->createMany($items);

            return $order;
        });
        StaffAuditLog::record($send ? 'officine.purchase.ordered' : 'officine.purchase.drafted', $order, null, ['total' => $order->total, 'lignes' => count($items)]);

        return response()->json(['message' => $send ? "Commande {$order->reference} enregistrée comme envoyée au fournisseur." : "Brouillon {$order->reference} enregistré.", 'order' => ['id' => $order->id, 'reference' => $order->reference]], 201);
    }

    public function updateOrder(Request $request, int $shop, int $order): JsonResponse
    {
        $shopId = $this->shopId($request);
        $model = PurchaseOrder::where('shop_id', $shopId)->findOrFail($order);
        abort_unless($model->status === 'draft', 422, 'Seul un brouillon peut être modifié.');
        $data = $this->orderRules($request, $shopId);
        $items = Purchasing::checkItems($shopId, $data['items']);
        $old = ['total' => $model->total];

        DB::connection('pharma')->transaction(function () use ($model, $data, $items) {
            $model->items()->delete();
            $model->items()->createMany($items);
            $model->update(['supplier_id' => $data['supplier_id'], 'expected_at' => $data['expected_at'] ?? null, 'notes' => $data['notes'] ?? null, 'total' => Purchasing::total($items)]);
            if ($data['send'] ?? false) {
                $model->update(['status' => 'ordered', 'ordered_at' => now()]);
            }
        });
        StaffAuditLog::record(($data['send'] ?? false) ? 'officine.purchase.ordered' : 'officine.purchase.updated', $model, $old, ['total' => $model->total]);

        return response()->json(['message' => ($data['send'] ?? false) ? "Commande {$model->reference} envoyée." : 'Brouillon mis à jour.']);
    }

    public function sendOrder(Request $request, int $shop, int $order): JsonResponse
    {
        $model = PurchaseOrder::where('shop_id', $this->shopId($request))->findOrFail($order);
        abort_unless($model->status === 'draft', 422, 'Cette commande a déjà été envoyée.');
        $model->update(['status' => 'ordered', 'ordered_at' => now()]);
        StaffAuditLog::record('officine.purchase.ordered', $model, ['status' => 'draft'], ['status' => 'ordered']);

        return response()->json(['message' => "Commande {$model->reference} marquée comme envoyée au fournisseur."]);
    }

    public function cancelOrder(Request $request, int $shop, int $order): JsonResponse
    {
        $model = PurchaseOrder::where('shop_id', $this->shopId($request))->withCount('deliveries')->findOrFail($order);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        abort_unless(in_array($model->status, ['draft', 'ordered'], true) && $model->deliveries_count === 0, 422, 'Une commande déjà livrée (même en partie) ne peut plus être annulée : soldez-la.');
        $old = $model->status;
        $model->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $data['reason']]);
        StaffAuditLog::record('officine.purchase.cancelled', $model, ['status' => $old], ['status' => 'cancelled'], $data['reason']);

        return response()->json(['message' => "Commande {$model->reference} annulée."]);
    }

    /** Solder une commande reçue en partie : le reste ne sera pas livré. */
    public function closeOrder(Request $request, int $shop, int $order): JsonResponse
    {
        $model = PurchaseOrder::where('shop_id', $this->shopId($request))->findOrFail($order);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        abort_unless($model->status === 'partial', 422, 'Seule une commande reçue en partie peut être soldée.');
        $model->update(['status' => 'received', 'received_at' => now(), 'notes' => trim(($model->notes ? $model->notes . ' · ' : '') . 'Soldée : ' . $data['reason'])]);
        StaffAuditLog::record('officine.purchase.closed', $model, ['status' => 'partial'], ['status' => 'received'], $data['reason']);

        return response()->json(['message' => "Commande {$model->reference} soldée."]);
    }

    public function receive(Request $request, int $shop, int $order): JsonResponse
    {
        $model = PurchaseOrder::where('shop_id', $this->shopId($request))->findOrFail($order);
        $data = $request->validate([
            'delivered_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'delivery_note' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.lot_number' => ['required', 'string', 'max:60'],
            'items.*.expiry_date' => ['required', 'date_format:Y-m-d', 'after:today'],
        ], [
            'items.required' => 'Indiquez au moins un produit reçu.',
            'items.*.lot_number.required' => 'Le numéro de lot est obligatoire.',
            'items.*.expiry_date.required' => 'La date de péremption est obligatoire.',
            'items.*.expiry_date.after' => 'Ce lot est déjà périmé : il ne peut pas entrer en stock.',
            'delivered_at.before_or_equal' => 'La date de livraison ne peut pas être dans le futur.',
        ]);

        $delivery = Purchasing::receive($model, $data['items'], $data, $request->user()->name);
        $model->refresh();
        StaffAuditLog::record('officine.purchase.received', $model, null, ['livraison' => $delivery->id, 'unites' => $delivery->items->sum('quantity'), 'statut' => $model->status], $data['delivery_note'] ?? null);

        return response()->json([
            'message' => 'Livraison enregistrée : ' . $delivery->items->sum('quantity') . ' unité(s) ajoutée(s) au stock.' . ($model->status === 'received' ? ' Commande entièrement reçue.' : ''),
            'status' => $model->status,
        ], 201);
    }

    private function orderRules(Request $request, int $shopId): array
    {
        return $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('pharma.suppliers', 'id')->where('shop_id', $shopId)->where('active', true)],
            'expected_at' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:500'],
            'send' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_cost' => ['required', 'integer', 'min:0', 'max:10000000'],
        ], [
            'supplier_id.exists' => 'Choisissez un fournisseur actif de cette officine.',
            'items.required' => 'Ajoutez au moins un produit.',
            'items.min' => 'Ajoutez au moins un produit.',
        ]);
    }

    // ───── Factures fournisseurs ─────

    public function invoices(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $v = $request->validate([
            'status' => ['nullable', Rule::in(array_merge(array_keys(SupplierInvoice::STATUSES), ['open', 'overdue']))],
            'supplier_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $page = SupplierInvoice::where('shop_id', $shopId)->with(['supplier:id,name', 'order:id,reference', 'payments.account:id,name'])
            ->when($v['status'] ?? null, fn ($q, $s) => match ($s) {
                'open' => $q->whereIn('status', ['unpaid', 'partial']),
                'overdue' => $q->whereIn('status', ['unpaid', 'partial'])->whereDate('due_date', '<', today()),
                default => $q->where('status', $s),
            })
            ->when($v['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
            ->orderByRaw("CASE WHEN status IN ('unpaid','partial') THEN 0 ELSE 1 END")->orderBy('due_date')->latest('id')
            ->paginate($v['per_page'] ?? 30);

        return response()->json([...$page->toArray(), 'data' => collect($page->items())->map(fn ($i) => [
            ...$i->only(['id', 'number', 'amount', 'paid_amount', 'status', 'note', 'recorded_by', 'cancel_reason']),
            'invoice_date' => $i->invoice_date->toDateString(), 'due_date' => $i->due_date?->toDateString(), 'overdue' => $i->overdue(),
            'supplier' => $i->supplier?->only(['id', 'name']), 'order' => $i->order?->only(['id', 'reference']),
            'payments' => $i->payments->map(fn ($p) => ['id' => $p->id, 'date' => $p->date->toDateString(), 'amount' => $p->amount, 'account' => $p->account?->name, 'recorded_by' => $p->recorded_by]),
        ])]);
    }

    public function storeInvoice(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('pharma.suppliers', 'id')->where('shop_id', $shopId)],
            'purchase_order_id' => ['nullable', 'integer', Rule::exists('pharma.purchase_orders', 'id')->where('shop_id', $shopId)->where('supplier_id', $request->input('supplier_id'))],
            'number' => ['required', 'string', 'max:60', Rule::unique('pharma.supplier_invoices', 'number')->where('shop_id', $shopId)->where('supplier_id', $request->input('supplier_id'))],
            'invoice_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_date'],
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'number.unique' => 'Cette facture de ce fournisseur est déjà enregistrée.',
            'purchase_order_id.exists' => 'Cette commande n’est pas une commande de ce fournisseur.',
            'invoice_date.before_or_equal' => 'La date de facture ne peut pas être dans le futur.',
        ]);
        $supplier = Supplier::where('shop_id', $shopId)->findOrFail($data['supplier_id']);
        if (empty($data['due_date']) && $supplier->payment_terms_days !== null) {
            $data['due_date'] = \Illuminate\Support\Carbon::parse($data['invoice_date'])->addDays($supplier->payment_terms_days)->toDateString();
        }
        $invoice = SupplierInvoice::create($data + ['shop_id' => $shopId, 'recorded_by' => $request->user()->name]);
        StaffAuditLog::record('officine.invoice.created', $invoice, null, ['montant' => $invoice->amount, 'fournisseur' => $supplier->name]);

        return response()->json(['message' => "Facture {$invoice->number} enregistrée.", 'invoice' => ['id' => $invoice->id]], 201);
    }

    public function payInvoice(Request $request, int $shop, int $invoice): JsonResponse
    {
        $shopId = $this->shopId($request);
        $model = SupplierInvoice::where('shop_id', $shopId)->findOrFail($invoice);
        Accounting::setup($shopId);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'accounting_account_id' => ['required', 'integer', Rule::exists('pharma.accounting_accounts', 'id')->where('shop_id', $shopId)->where('active', true)],
        ], ['accounting_account_id.exists' => 'Choisissez un compte de cette officine.', 'date.before_or_equal' => 'Un règlement ne peut pas être daté dans le futur.']);

        $payment = Purchasing::pay($model, $data, $request->user()->name);
        $model->refresh();
        StaffAuditLog::record('officine.invoice.paid', $model, null, ['reglement' => $payment->amount, 'reste' => $model->amount - $model->paid_amount]);

        return response()->json(['message' => 'Règlement enregistré et ajouté aux dépenses de la comptabilité.' . ($model->status === 'paid' ? ' Facture soldée.' : ''), 'status' => $model->status], 201);
    }

    public function cancelInvoice(Request $request, int $shop, int $invoice): JsonResponse
    {
        $model = SupplierInvoice::where('shop_id', $this->shopId($request))->findOrFail($invoice);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        if ($model->paid_amount > 0 || $model->status === 'cancelled') {
            throw ValidationException::withMessages(['reason' => 'Une facture déjà réglée (même en partie) ou annulée ne peut pas être annulée.']);
        }
        $model->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $data['reason']]);
        StaffAuditLog::record('officine.invoice.cancelled', $model, ['status' => 'unpaid'], ['status' => 'cancelled'], $data['reason']);

        return response()->json(['message' => "Facture {$model->number} annulée."]);
    }

    /** Comptes de trésorerie pour le règlement d'une facture. */
    public function accounts(Request $request): JsonResponse
    {
        $shopId = $this->shopId($request);
        Accounting::setup($shopId);

        return response()->json(['accounts' => \App\Models\AccountingAccount::where('shop_id', $shopId)->where('active', true)->orderBy('id')->get(['id', 'name', 'type'])]);
    }
}
