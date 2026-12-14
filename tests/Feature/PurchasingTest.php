<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Expense;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Fournisseurs, commandes fournisseurs, réceptions (→ stock) et factures (→ comptabilité). */
class PurchasingTest extends PharmaTestCase
{
    use CreatesShopData;

    private function pharmacy(): array
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();

        return [$seller->shop, $this->productOf($seller, ['name' => 'Doliprane', 'price' => 1500, 'stock' => 10]), $this->productOf($seller, ['name' => 'Coartem', 'price' => 4000, 'stock' => 0])];
    }

    private function staff(int $shopId, string $role): array
    {
        $this->app['auth']->forgetGuards();
        $s = StaffUser::create(['name' => 'Agent ' . $role, 'email' => $role . uniqid() . '@officine.test', 'password' => 'MotDePasse123', 'role_id' => null]);
        StaffPharmacy::create(['staff_user_id' => $s->id, 'shop_id' => $shopId, 'role_id' => Role::where('slug', $role)->value('id')]);
        $token = $this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token');

        return $this->backofficeHeaders($token);
    }

    public function test_commande_livraison_partielle_stock_et_lots(): void
    {
        [$shop, $doli, $coartem] = $this->pharmacy();
        $base = "/api/backoffice/officine/{$shop->id}";
        $h = $this->staff($shop->id, 'gestionnaire');

        $supplier = $this->postJson("{$base}/suppliers", ['name' => 'Laborex Congo', 'phone' => '+242 06 000 00 00', 'payment_terms_days' => 30], $h)->assertCreated()->json('supplier.id');
        $this->postJson("{$base}/suppliers", ['name' => 'Laborex Congo'], $h)->assertUnprocessable()->assertJsonValidationErrors('name');

        // Doublon de produit et produit d'une autre pharmacie refusés.
        $other = $this->productOf($this->seller(), ['name' => 'Ailleurs']);
        $this->postJson("{$base}/purchase-orders", ['supplier_id' => $supplier, 'items' => [['product_id' => $doli->id, 'quantity' => 1, 'unit_cost' => 1], ['product_id' => $doli->id, 'quantity' => 2, 'unit_cost' => 1]]], $h)->assertUnprocessable();
        $this->postJson("{$base}/purchase-orders", ['supplier_id' => $supplier, 'items' => [['product_id' => $other->id, 'quantity' => 1, 'unit_cost' => 1]]], $h)->assertUnprocessable()->assertJsonValidationErrors('items.0.product_id');

        $id = $this->postJson("{$base}/purchase-orders", ['supplier_id' => $supplier, 'expected_at' => now()->addDays(3)->toDateString(), 'items' => [
            ['product_id' => $doli->id, 'quantity' => 100, 'unit_cost' => 900],
            ['product_id' => $coartem->id, 'quantity' => 20, 'unit_cost' => 2500],
        ]], $h)->assertCreated()->assertJsonPath('order.reference', 'BC-' . now()->format('Y') . '-0001')->json('order.id');
        $order = $this->getJson("{$base}/purchase-orders/{$id}", $h)->assertOk()->assertJsonPath('order.status', 'draft')->assertJsonPath('order.total', 140000)->json('order');
        [$l1, $l2] = array_column($order['items'], 'id');

        // Un brouillon ne se réceptionne pas.
        $this->postJson("{$base}/purchase-orders/{$id}/receive", ['items' => [['item_id' => $l1, 'quantity' => 1, 'lot_number' => 'A', 'expiry_date' => now()->addYear()->toDateString()]]], $h)->assertUnprocessable();
        $this->postJson("{$base}/purchase-orders/{$id}/send", [], $h)->assertOk();

        // Livraison 1 : tout le Doliprane, 5 Coartem ; périmé et surplus refusés.
        $this->postJson("{$base}/purchase-orders/{$id}/receive", ['items' => [['item_id' => $l1, 'quantity' => 101, 'lot_number' => 'A', 'expiry_date' => now()->addYear()->toDateString()]]], $h)->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
        $this->postJson("{$base}/purchase-orders/{$id}/receive", ['items' => [['item_id' => $l1, 'quantity' => 1, 'lot_number' => 'A', 'expiry_date' => now()->subDay()->toDateString()]]], $h)->assertUnprocessable();
        $this->postJson("{$base}/purchase-orders/{$id}/receive", ['delivery_note' => 'BL-77', 'items' => [
            ['item_id' => $l1, 'quantity' => 100, 'lot_number' => 'DOL-2701', 'expiry_date' => now()->addYears(2)->toDateString()],
            ['item_id' => $l2, 'quantity' => 5, 'lot_number' => 'COA-11', 'expiry_date' => now()->addYear()->toDateString()],
        ]], $h)->assertCreated()->assertJsonPath('status', 'partial');

        $this->assertSame(110, Product::find($doli->id)->stock);
        $this->assertSame(5, Product::find($coartem->id)->stock);
        $this->assertDatabaseHas('product_batches', ['product_id' => $doli->id, 'lot_number' => 'DOL-2701', 'remaining' => 100, 'supplier' => 'Laborex Congo'], 'pharma');
        $mv = StockMovement::where('product_id', $doli->id)->latest('id')->first();
        $this->assertSame('entree', $mv->reason);
        $this->assertStringContainsString('BC-', (string) $mv->note);
        $this->assertSame(ProductBatch::where('lot_number', 'DOL-2701')->value('id'), $mv->batch_id);

        // Une commande livrée ne s'annule plus ; on la solde.
        $this->postJson("{$base}/purchase-orders/{$id}/cancel", ['reason' => 'Erreur'], $h)->assertUnprocessable();
        $this->postJson("{$base}/purchase-orders/{$id}/close", ['reason' => 'Rupture chez le grossiste'], $h)->assertOk();
        $this->getJson("{$base}/purchase-orders/{$id}", $h)->assertJsonPath('order.status', 'received')->assertJsonCount(1, 'order.deliveries');
        $this->postJson("{$base}/purchase-orders/{$id}/receive", ['items' => [['item_id' => $l2, 'quantity' => 1, 'lot_number' => 'X', 'expiry_date' => now()->addYear()->toDateString()]]], $h)->assertUnprocessable();

        // Deuxième commande : référence suivante, annulation avec motif.
        $id2 = $this->postJson("{$base}/purchase-orders", ['supplier_id' => $supplier, 'send' => true, 'items' => [['product_id' => $coartem->id, 'quantity' => 3, 'unit_cost' => 2500]]], $h)
            ->assertCreated()->assertJsonPath('order.reference', 'BC-' . now()->format('Y') . '-0002')->json('order.id');
        $this->postJson("{$base}/purchase-orders/{$id2}/cancel", [], $h)->assertUnprocessable();
        $this->postJson("{$base}/purchase-orders/{$id2}/cancel", ['reason' => 'Prix trop élevé'], $h)->assertOk();

        $this->getJson("{$base}/purchasing/summary", $h)->assertOk()->assertJsonPath('suppliers', 1)->assertJsonPath('orders_waiting', 0)->assertJsonPath('purchased_month', 140000);
        $this->assertDatabaseHas('staff_audit_logs', ['action' => 'officine.purchase.received', 'shop_id' => $shop->id], 'backoffice');
    }

    public function test_facture_reglements_et_comptabilite(): void
    {
        [$shop, $doli] = $this->pharmacy();
        $base = "/api/backoffice/officine/{$shop->id}";
        $g = $this->staff($shop->id, 'gestionnaire');
        $supplier = $this->postJson("{$base}/suppliers", ['name' => 'UCPP', 'payment_terms_days' => 30], $g)->json('supplier.id');
        $c = $this->staff($shop->id, 'comptable');

        // Le comptable consulte mais ne passe pas de commande ; le gestionnaire ne règle pas de facture.
        $this->getJson("{$base}/suppliers", $c)->assertOk()->assertJsonPath('suppliers.0.name', 'UCPP');
        $this->postJson("{$base}/purchase-orders", ['supplier_id' => $supplier, 'items' => [['product_id' => $doli->id, 'quantity' => 1, 'unit_cost' => 1]]], $c)->assertForbidden();
        $this->app['auth']->forgetGuards(); // le garde garde l'utilisateur précédent en mémoire
        $this->postJson("{$base}/supplier-invoices", ['supplier_id' => $supplier, 'number' => 'F1', 'invoice_date' => today()->toDateString(), 'amount' => 1000], $g)->assertForbidden();
        $this->app['auth']->forgetGuards();

        $inv = $this->postJson("{$base}/supplier-invoices", ['supplier_id' => $supplier, 'number' => 'FAC-2026-118', 'invoice_date' => today()->toDateString(), 'amount' => 90000], $c)->assertCreated()->json('invoice.id');
        $this->postJson("{$base}/supplier-invoices", ['supplier_id' => $supplier, 'number' => 'FAC-2026-118', 'invoice_date' => today()->toDateString(), 'amount' => 1], $c)->assertUnprocessable()->assertJsonValidationErrors('number');
        $row = collect($this->getJson("{$base}/supplier-invoices", $c)->assertOk()->json('data'))->firstWhere('id', $inv);
        $this->assertSame(today()->addDays(30)->toDateString(), $row['due_date'], 'échéance = délai du fournisseur');

        $cash = collect($this->getJson("{$base}/supplier-invoices/accounts", $c)->assertOk()->json('accounts'))->firstWhere('type', 'cash')['id'];
        $this->postJson("{$base}/supplier-invoices/{$inv}/payments", ['date' => today()->toDateString(), 'amount' => 90001, 'accounting_account_id' => $cash], $c)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson("{$base}/supplier-invoices/{$inv}/payments", ['date' => today()->toDateString(), 'amount' => 40000, 'accounting_account_id' => $cash], $c)->assertCreated()->assertJsonPath('status', 'partial');
        $this->postJson("{$base}/supplier-invoices/{$inv}/cancel", ['reason' => 'Doublon'], $c)->assertUnprocessable();
        $this->postJson("{$base}/supplier-invoices/{$inv}/payments", ['date' => today()->toDateString(), 'amount' => 50000, 'accounting_account_id' => $cash], $c)->assertCreated()->assertJsonPath('status', 'paid');

        // Deux dépenses « Achats » en comptabilité, avec le n° de facture.
        $expenses = Expense::where('shop_id', $shop->id)->with('category')->get();
        $this->assertSame(90000, (int) $expenses->sum('amount'));
        $this->assertTrue($expenses->every(fn ($e) => $e->reference === 'FAC-2026-118' && $e->category->name === 'Achats de médicaments et produits'));
        $this->getJson("{$base}/purchasing/summary", $c)->assertJsonPath('to_pay', 0);
        $this->getJson("{$base}/suppliers", $c)->assertJsonPath('suppliers.0.balance', 0);
    }

    public function test_cloisonnement_entre_pharmacies(): void
    {
        [$shopA, $doliA] = $this->pharmacy();
        [$shopB] = $this->pharmacy();
        $a = $this->staff($shopA->id, 'titulaire');
        $supplier = $this->postJson("/api/backoffice/officine/{$shopA->id}/suppliers", ['name' => 'Grossiste A'], $a)->json('supplier.id');
        $order = $this->postJson("/api/backoffice/officine/{$shopA->id}/purchase-orders", ['supplier_id' => $supplier, 'items' => [['product_id' => $doliA->id, 'quantity' => 2, 'unit_cost' => 100]]], $a)->json('order.id');

        $b = $this->staff($shopB->id, 'titulaire'); // (réinitialise le garde)
        $this->getJson("/api/backoffice/officine/{$shopA->id}/suppliers", $b)->assertForbidden();
        $this->getJson("/api/backoffice/officine/{$shopB->id}/purchase-orders/{$order}", $b)->assertNotFound();
        $this->getJson("/api/backoffice/officine/{$shopB->id}/suppliers", $b)->assertOk()->assertJsonCount(0, 'suppliers');
        // Le fournisseur de A n'est pas utilisable par B.
        $this->postJson("/api/backoffice/officine/{$shopB->id}/supplier-invoices", ['supplier_id' => $supplier, 'number' => 'X', 'invoice_date' => today()->toDateString(), 'amount' => 5], $b)->assertUnprocessable()->assertJsonValidationErrors('supplier_id');

        // Caissier et préparateur : pas d'accès aux achats.
        $this->getJson("/api/backoffice/officine/{$shopA->id}/suppliers", $this->staff($shopA->id, 'caissier'))->assertForbidden();
    }
}
