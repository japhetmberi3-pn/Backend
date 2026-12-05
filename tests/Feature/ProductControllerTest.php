<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\CreatesShopData;
use Tests\TestCase;

class ProductControllerTest extends TestCase
{
    use RefreshDatabase, CreatesShopData;

    public function test_un_vendeur_peut_creer_un_produit_dans_sa_boutique(): void
    {
        $seller = $this->seller();

        $this->actingAs($seller, 'sanctum')
            ->postJson('/api/products', [
                'name' => 'Ordinateur HP',
                'description' => 'Ordinateur portable HP',
                'price' => 500000,
                'stock' => 10,
            ])
            ->assertCreated()
            ->assertJsonPath('message', 'Produit créé avec succès.')
            ->assertJsonPath('product.name', 'Ordinateur HP');

        $this->assertDatabaseHas('products', [
            'user_id' => $seller->id,
            'shop_id' => $seller->shop->id,
            'name' => 'Ordinateur HP',
        ]);
    }

    public function test_un_vendeur_sans_boutique_ne_peut_pas_creer_de_produit(): void
    {
        $seller = \App\Models\User::factory()->create(['role' => 'vendeur']);

        $this->actingAs($seller, 'sanctum')
            ->postJson('/api/products', [
                'name' => 'Ordinateur HP',
                'price' => 500000,
                'stock' => 10,
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('products', 0);
    }

    public function test_un_client_voit_tous_les_produits(): void
    {
        $sellerA = $this->seller();
        $sellerB = $this->seller();
        $this->productOf($sellerA, ['name' => 'Ordinateur HP']);
        $this->productOf($sellerB, ['name' => 'Souris Logitech']);

        $this->actingAs($this->client(), 'sanctum')
            ->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonFragment(['name' => 'Ordinateur HP'])
            ->assertJsonFragment(['name' => 'Souris Logitech']);
    }

    public function test_un_vendeur_ne_voit_que_ses_produits(): void
    {
        $sellerA = $this->seller();
        $sellerB = $this->seller();
        $this->productOf($sellerA, ['name' => 'Ordinateur HP']);
        $this->productOf($sellerB, ['name' => 'Souris Logitech']);

        $this->actingAs($sellerA, 'sanctum')
            ->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Ordinateur HP']);
    }

    public function test_tout_le_monde_peut_voir_un_produit(): void
    {
        $product = $this->productOf($this->seller(), [
            'name' => 'Ordinateur HP',
        ]);

        $this->getJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('id', $product->id)
            ->assertJsonPath('name', 'Ordinateur HP');
    }

    public function test_un_vendeur_peut_modifier_son_produit(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);

        $this->actingAs($seller, 'sanctum')
            ->putJson("/api/products/{$product->id}", [
                'name' => 'Nouvel ordinateur',
                'price' => 600000,
                'stock' => 15,
            ])
            ->assertOk()
            ->assertJsonPath('product.name', 'Nouvel ordinateur');

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Nouvel ordinateur',
            'stock' => 15,
        ]);
    }

    public function test_un_vendeur_peut_supprimer_son_produit(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);

        $this->actingAs($seller, 'sanctum')
            ->deleteJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Produit supprimé avec succès.');

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_la_recherche_publique_trouve_un_produit(): void
    {
        $this->productOf($this->seller(), ['name' => 'Casque audio']);
        $this->productOf($this->seller(), ['name' => 'Clavier']);

        $this->getJson('/api/products/search?q=casque')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Casque audio']);
    }
}
