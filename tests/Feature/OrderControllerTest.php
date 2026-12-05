<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\TestCase;

class OrderControllerTest extends TestCase
{
    use RefreshDatabase, CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    public function test_un_client_peut_acheter_un_produit(): void
    {
        $client = $this->client();
        $product = $this->productOf($this->seller(), [
            'price' => 500000,
            'stock' => 10,
        ]);

        $orderId = $this->orderAs($client, [[$product, 2]]);

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'user_id' => $client->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 500000,
        ]);

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'stock' => 8,
        ]);
    }

    public function test_le_prix_vient_de_la_base_et_pas_du_client(): void
    {
        $client = $this->client();
        $product = $this->productOf($this->seller(), ['price' => 500000]);

        $this->actingAs($client, 'sanctum')
            ->postJson('/api/orders', [
                'order_type' => 'purchase',
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'price' => 1,
                ]],
            ])
            ->assertCreated();

        $this->assertDatabaseHas('order_items', [
            'product_id' => $product->id,
            'price' => 500000,
        ]);
    }

    public function test_stock_insuffisant_renvoie_422_sans_rien_enregistrer(): void
    {
        $client = $this->client();
        $product = $this->productOf($this->seller(), ['stock' => 2]);

        $this->actingAs($client, 'sanctum')
            ->postJson('/api/orders', [
                'order_type' => 'purchase',
                'items' => [['product_id' => $product->id, 'quantity' => 5]],
            ])
            ->assertStatus(422)
            ->assertJsonMissingPath('error');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'stock' => 2,
        ]);
    }

    public function test_une_livraison_exige_une_adresse(): void
    {
        $product = $this->productOf($this->seller());

        $this->actingAs($this->client(), 'sanctum')
            ->postJson('/api/orders', [
                'order_type' => 'delivery',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recipient_name', 'phone', 'city', 'address']);
    }

    public function test_un_utilisateur_non_authentifie_ne_peut_pas_acheter(): void
    {
        $this->postJson('/api/orders', [
            'order_type' => 'purchase',
            'items' => [['product_id' => 1, 'quantity' => 1]],
        ])->assertUnauthorized();
    }

    public function test_un_client_voit_ses_commandes(): void
    {
        $client = $this->client();
        $product = $this->productOf($this->seller());
        $orderId = $this->orderAs($client, [[$product, 1]]);

        $this->actingAs($client, 'sanctum')
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $orderId);
    }

    public function test_une_commande_possede_un_client_et_des_articles(): void
    {
        $client = $this->client();
        $product = $this->productOf($this->seller());
        $order = Order::find($this->orderAs($client, [[$product, 2]]));

        $this->assertTrue($order->user->is($client));
        $this->assertTrue($order->items->first()->product->is($product));
    }

    public function test_un_vendeur_peut_changer_le_statut_de_sa_commande(): void
    {
        $seller = $this->seller();
        $orderId = $this->orderAs($this->client(), [[$this->productOf($seller), 1]]);

        $this->actingAs($seller, 'sanctum')
            ->patchJson("/api/orders/{$orderId}/status", ['status' => 'shipped'])
            ->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'shipped']);
    }
}
