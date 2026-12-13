<?php

namespace Tests\Feature;

use App\Services\CounterReceiptPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\CreatesShopData;
use Tests\TestCase;

/** Outils vendeur repris de PharmaConnect, utilisés depuis ShopX (sans en-tête X-App). */
class ShopXSellerToolsTest extends TestCase
{
    use CreatesShopData;
    use RefreshDatabase;

    private array $h = ['Accept' => 'application/json'];

    public function test_caisse_et_comptabilite_d_une_boutique_shopx(): void
    {
        $seller = $this->seller();
        $p = $this->productOf($seller, ['name' => 'Casque Bluetooth', 'price' => 12000, 'stock' => 5]);
        $this->actingAs($seller, 'sanctum');

        $this->postJson('/api/shop/cash/open', ['opening_float' => 10000], $this->h)->assertCreated();
        $this->getJson('/api/shop/cash/products?q=Casque', $this->h)->assertOk()->assertJsonPath('0.price', 12000);
        $sale = $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 2]], 'payment_method' => 'cash', 'amount_received' => 25000], $this->h)
            ->assertCreated()->assertJsonPath('sale.total', 24000)->assertJsonPath('sale.change_given', 1000);
        $this->assertSame(3, $p->fresh()->stock);

        // Reçu au nom de ShopX (et non de PharmaConnect).
        $receipt = $this->get('/api/shop/cash/sales/' . $sale->json('sale.id') . '/receipt', $this->h)->assertOk();
        $this->assertSame('application/pdf', $receipt->headers->get('Content-Type'));

        // Stock insuffisant : message de la boutique.
        $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 99]], 'payment_method' => 'cash'], $this->h)->assertUnprocessable();

        // La vente apparaît dans la comptabilité de la boutique.
        $summary = $this->getJson('/api/shop/accounting/summary', $this->h)->assertOk();
        $this->assertSame(24000, (int) $summary->json('revenue'));

        $this->postJson('/api/shop/cash/close', ['counted_cash' => 34000], $this->h)->assertOk()->assertJsonPath('session.open', false);
    }

    public function test_messages_et_recu_disent_boutique_et_shopx(): void
    {
        $this->actingAs($this->client(), 'sanctum');
        $this->getJson('/api/shop/cash', $this->h)->assertNotFound()->assertJsonPath('message', 'Vous n’avez pas encore de boutique.');
        $this->getJson('/api/shop/accounting/summary', $this->h)->assertNotFound()->assertJsonPath('message', 'Vous n’avez pas encore de boutique.');

        $seller = $this->seller();
        $this->actingAs($seller, 'sanctum');
        $p = $this->productOf($seller, ['price' => 5000, 'stock' => 2]);
        $this->postJson('/api/shop/cash/open', ['opening_float' => 0], $this->h)->assertCreated();
        $id = $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_received' => 5000], $this->h)->json('sale.id');
        $this->assertNotNull($id);
        $this->assertSame('ShopX', CounterReceiptPdf::brand()); // en-tête du reçu

        // Position de la boutique sur la carte (ShopX) puis liste triée par distance.
        $this->patchJson('/api/shop/location', ['latitude' => -4.2634, 'longitude' => 15.2429], $this->h)->assertOk()->assertJsonPath('message', 'Position enregistrée.');
        $this->getJson('/api/shops?lat=-4.27&lng=15.25', $this->h)->assertOk()->assertJsonPath('0.id', $seller->shop->id);
        $this->patchJson('/api/shop/location', ['latitude' => 48.85, 'longitude' => 2.35], $this->h)->assertUnprocessable(); // hors du Congo
    }
}
