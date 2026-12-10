<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\CounterSale;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Caisse et vente au comptoir (§10) : ouverture, vente, encaissement, reçu, annulation, fermeture, rapport du jour,
 * côté espace pharmacie du site et côté officine du back-office ; isolation et droits par rôle.
 */
class CashRegisterTest extends PharmaTestCase
{
    use CreatesShopData;

    private function pharmacy(array $product = []): array
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller(['name' => 'Dr Mabiala']);
        $p = $this->productOf($seller, $product + ['name' => 'Doliprane 500 mg', 'price' => 1500, 'stock' => 10]);

        return [$seller, $seller->shop, $p];
    }

    private function staff(int $shopId, string $role): array
    {
        $this->app['auth']->forgetGuards();
        $s = StaffUser::create(['name' => 'Awa ' . $role, 'email' => $role . uniqid() . '@officine.test', 'password' => 'MotDePasse123', 'role_id' => null]);
        StaffPharmacy::create(['staff_user_id' => $s->id, 'shop_id' => $shopId, 'role_id' => Role::where('slug', $role)->value('id')]);
        $token = $this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token');

        return $this->backofficeHeaders($token);
    }

    public function test_parcours_complet_du_pharmacien_sur_le_site(): void
    {
        [$seller, $shop, $p] = $this->pharmacy();
        ProductBatch::create(['shop_id' => $shop->id, 'product_id' => $p->id, 'lot_number' => 'A1', 'expiry_date' => now()->addMonths(2), 'quantity' => 4, 'remaining' => 4]);
        ProductBatch::create(['shop_id' => $shop->id, 'product_id' => $p->id, 'lot_number' => 'B2', 'expiry_date' => now()->addYear(), 'quantity' => 6, 'remaining' => 6]);
        $h = $this->pharmaHeaders();
        $this->actingAs($seller, 'sanctum');

        // Vente impossible caisse fermée.
        $sale = ['items' => [['product_id' => $p->id, 'quantity' => 5]], 'payment_method' => 'cash', 'amount_received' => 10000];
        $this->postJson('/api/shop/cash/sales', $sale, $h)->assertUnprocessable()->assertJsonValidationErrors(['session']);

        $this->postJson('/api/shop/cash/open', ['opening_float' => 5000], $h)->assertCreated()->assertJsonPath('session.open', true);
        $this->postJson('/api/shop/cash/open', ['opening_float' => 0], $h)->assertUnprocessable(); // une seule caisse ouverte

        // Recherche par code-barres / nom.
        $this->getJson('/api/shop/cash/products?q=Doli', $h)->assertOk()->assertJsonPath('0.price', 1500);

        // Vente : le prix envoyé par le client est ignoré, la monnaie est calculée, les lots sortent dans l'ordre de péremption.
        $res = $this->postJson('/api/shop/cash/sales', $sale + ['items' => [['product_id' => $p->id, 'quantity' => 5, 'price' => 1]]], $h)->assertCreated();
        $res->assertJsonPath('sale.total', 7500)->assertJsonPath('sale.change_given', 2500)->assertJsonPath('sale.seller_name', 'Dr Mabiala');
        $this->assertMatchesRegularExpression('/^V\d{6}-0001$/', $res->json('sale.number'));
        $this->assertSame(5, $p->fresh()->stock);
        $this->assertSame([0, 5], ProductBatch::where('product_id', $p->id)->orderBy('expiry_date')->pluck('remaining')->all());
        $this->assertSame('vente_comptoir', StockMovement::where('product_id', $p->id)->latest('id')->value('reason'));

        // Mobile Money : référence obligatoire ; stock insuffisant refusé.
        $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'mtn'], $h)
            ->assertUnprocessable()->assertJsonValidationErrors(['payment_reference']);
        $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 99]], 'payment_method' => 'cash'], $h)
            ->assertUnprocessable()->assertJsonValidationErrors(['items']);
        $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_received' => 100], $h)
            ->assertUnprocessable()->assertJsonValidationErrors(['amount_received']);
        $mobile = $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'airtel', 'payment_reference' => 'AM123456'], $h)->assertCreated();

        // Reçu PDF.
        $pdf = $this->get('/api/shop/cash/sales/' . $res->json('sale.id') . '/receipt', $h)->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        // Annulation : motif obligatoire, stock et lot remis.
        $this->postJson('/api/shop/cash/sales/' . $mobile->json('sale.id') . '/cancel', [], $h)->assertUnprocessable();
        $this->postJson('/api/shop/cash/sales/' . $mobile->json('sale.id') . '/cancel', ['reason' => 'Erreur de produit'], $h)->assertOk()->assertJsonPath('sale.status', 'cancelled');
        $this->assertSame(5, $p->fresh()->stock);

        // Sortie d'espèces puis fermeture : attendu = 5000 + 7500 − 2000 = 10500 ; écart sans motif refusé.
        $this->postJson('/api/shop/cash/movements', ['type' => 'out', 'amount' => 2000, 'reason' => 'Achat fournitures'], $h)->assertCreated();
        $this->getJson('/api/shop/cash', $h)->assertJsonPath('session.expected_cash', 10500);
        $this->postJson('/api/shop/cash/close', ['counted_cash' => 10000], $h)->assertUnprocessable()->assertJsonValidationErrors(['closing_note']);
        $this->postJson('/api/shop/cash/close', ['counted_cash' => 10000, 'closing_note' => 'Billet manquant'], $h)->assertOk()
            ->assertJsonPath('session.difference', -500)->assertJsonPath('session.open', false);

        // Caisse fermée : plus d'annulation possible. Rapport du jour.
        $this->postJson('/api/shop/cash/sales/' . $res->json('sale.id') . '/cancel', ['reason' => 'Trop tard'], $h)->assertUnprocessable();
        $report = $this->getJson('/api/shop/cash/report', $h)->assertOk();
        $report->assertJsonPath('sales_count', 1)->assertJsonPath('sales_total', 7500)->assertJsonPath('cancelled_count', 1);
        $this->assertSame(7500, collect($report->json('by_method'))->firstWhere('method', 'cash')['total']);
        $this->assertSame('application/pdf', $this->get('/api/shop/cash/report?format=pdf', $h)->assertOk()->headers->get('Content-Type'));
    }

    public function test_ordonnance_verifiee_obligatoire_pour_un_produit_sur_ordonnance(): void
    {
        [$seller, , $p] = $this->pharmacy(['prescription_required' => true]);
        $h = $this->pharmaHeaders();
        $this->actingAs($seller, 'sanctum')->postJson('/api/shop/cash/open', ['opening_float' => 0], $h)->assertCreated();
        $sale = ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'cash'];

        $this->postJson('/api/shop/cash/sales', $sale, $h)->assertUnprocessable()->assertJsonValidationErrors(['prescription_checked']);
        $this->postJson('/api/shop/cash/sales', $sale + ['prescription_checked' => true, 'prescription_ref' => 'ORD-77'], $h)->assertCreated()
            ->assertJsonPath('sale.prescription_ref', 'ORD-77');
    }

    public function test_une_pharmacie_ne_peut_ni_vendre_ni_voir_les_produits_et_ventes_d_une_autre(): void
    {
        [$sellerA, , $pa] = $this->pharmacy();
        [$sellerB, $shopB, $pb] = $this->pharmacy();
        $h = $this->pharmaHeaders();

        $this->actingAs($sellerB, 'sanctum')->postJson('/api/shop/cash/open', ['opening_float' => 0], $h)->assertCreated();
        $saleB = $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $pb->id, 'quantity' => 1]], 'payment_method' => 'cash'], $h)->assertCreated()->json('sale.id');

        // A vend le produit de B : refusé, le stock de B ne bouge pas.
        $this->actingAs($sellerA, 'sanctum')->postJson('/api/shop/cash/open', ['opening_float' => 0], $h)->assertCreated();
        $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $pb->id, 'quantity' => 1]], 'payment_method' => 'cash'], $h)->assertUnprocessable();
        $this->assertSame(9, $pb->fresh()->stock);
        $this->assertSame([], collect($this->getJson('/api/shop/cash/products?q=Doli', $h)->json())->where('id', $pb->id)->values()->all());
        $this->getJson("/api/shop/cash/sales/{$saleB}", $h)->assertNotFound();
        $this->get("/api/shop/cash/sales/{$saleB}/receipt", $h)->assertNotFound();
        $this->postJson("/api/shop/cash/sales/{$saleB}/cancel", ['reason' => 'Pirate'], $h)->assertNotFound();
        $this->assertSame(0, $this->getJson('/api/shop/cash/sales', $h)->json('total'));

        // Back-office : un caissier de A n'a pas accès à la caisse de B.
        $cashierA = $this->staff($sellerA->shop->id, 'caissier');
        $this->getJson("/api/backoffice/officine/{$shopB->id}/cash", $cashierA)->assertForbidden();
        $this->getJson("/api/backoffice/officine/{$shopB->id}/cash/sales/{$saleB}", $cashierA)->assertForbidden();
        // …et ne voit pas une vente de B via sa propre pharmacie.
        $this->getJson("/api/backoffice/officine/{$sellerA->shop->id}/cash/sales/{$saleB}", $cashierA)->assertNotFound();
        unset($pa);
    }

    public function test_droits_des_roles_d_officine_sur_la_caisse(): void
    {
        [, $shop, $p] = $this->pharmacy();
        $base = "/api/backoffice/officine/{$shop->id}/cash";
        $sale = ['items' => [['product_id' => $p->id, 'quantity' => 2]], 'payment_method' => 'cash', 'amount_received' => 5000];

        // Caissier : ouvre, vend, imprime, ferme ; ne peut pas annuler.
        $cashier = $this->staff($shop->id, 'caissier');
        $this->postJson("{$base}/open", ['opening_float' => 1000], $cashier)->assertCreated();
        $id = $this->postJson("{$base}/sales", $sale, $cashier)->assertCreated()->assertJsonPath('sale.seller_name', 'Awa caissier')->json('sale.id');
        $this->get("{$base}/sales/{$id}/receipt", $cashier)->assertOk();
        $this->postJson("{$base}/sales/{$id}/cancel", ['reason' => 'Erreur'], $cashier)->assertForbidden();
        $this->assertTrue(StaffAuditLog::where('shop_id', $shop->id)->where('action', 'officine.sale.created')->exists());

        // Titulaire : peut annuler.
        $owner = $this->staff($shop->id, 'titulaire');
        $this->postJson("{$base}/sales/{$id}/cancel", ['reason' => 'Erreur de saisie'], $owner)->assertOk();
        $this->assertSame(10, $p->fresh()->stock);

        // Comptable : consulte ventes et rapport, ne vend pas et ne touche pas à la caisse.
        $accountant = $this->staff($shop->id, 'comptable');
        $this->getJson("{$base}/sales", $accountant)->assertOk()->assertJsonPath('total', 1);
        $this->getJson("{$base}/report", $accountant)->assertOk()->assertJsonPath('cancelled_count', 1);
        $this->postJson("{$base}/sales", $sale, $accountant)->assertForbidden();
        $this->postJson("{$base}/close", ['counted_cash' => 1000], $accountant)->assertForbidden();
        $this->getJson("{$base}/products?q=Doli", $accountant)->assertForbidden();

        // Préparateur : aucun accès à la caisse.
        $prep = $this->staff($shop->id, 'preparateur');
        $this->getJson($base, $prep)->assertForbidden();
        $this->getJson("{$base}/sales", $prep)->assertForbidden();

        // Fermeture par le caissier, rapport du jour et tableau de bord.
        $this->postJson("{$base}/close", ['counted_cash' => 1000], $this->staff($shop->id, 'caissier'))->assertOk()->assertJsonPath('session.difference', 0);
        $this->assertSame(1, CounterSale::where('shop_id', $shop->id)->count());
    }

    public function test_une_pharmacie_suspendue_ne_peut_pas_ouvrir_sa_caisse(): void
    {
        [$seller, $shop] = $this->pharmacy();
        $shop->forceFill(['account_status' => 'suspended'])->save();

        $this->actingAs($seller, 'sanctum')->postJson('/api/shop/cash/open', ['opening_float' => 0], $this->pharmaHeaders())
            ->assertUnprocessable()->assertJsonValidationErrors(['shop']);
    }

    public function test_un_client_sans_pharmacie_n_a_pas_de_caisse(): void
    {
        AppContext::use(AppContext::PHARMA);
        $client = \App\Models\User::factory()->create();

        $this->actingAs($client, 'sanctum')->getJson('/api/shop/cash', $this->pharmaHeaders())->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/shop/cash', ['X-App' => 'pharmaconnect', 'Accept' => 'application/json'])->assertUnauthorized();
    }
}
