<?php

namespace Tests;

use App\Models\Product;
use App\Models\Shop;
use App\Models\User;

/**
 * Helpers pour créer rapidement les données des tests.
 */
trait CreatesShopData
{
    protected function client(array $attributes = []): User
    {
        return User::factory()->create(['role' => 'client'] + $attributes);
    }

    protected function admin(array $attributes = []): User
    {
        return User::factory()->create(['role' => 'admin'] + $attributes);
    }

    /**
     * Vendeur avec sa boutique.
     */
    protected function seller(array $attributes = []): User
    {
        $seller = User::factory()->create(['role' => 'vendeur'] + $attributes);

        Shop::create([
            'user_id' => $seller->id,
            'name' => 'Boutique de ' . $seller->name,
            'description' => 'Boutique de test',
        ]);

        return $seller->fresh();
    }

    protected function productOf(User $seller, array $attributes = []): Product
    {
        return Product::create($attributes + [
            'user_id' => $seller->id,
            'shop_id' => $seller->shop->id,
            'name' => 'Ordinateur HP',
            'description' => 'Ordinateur portable',
            'price' => 500000,
            'stock' => 10,
        ]);
    }

    /**
     * Passe une commande « achat » via l'API et renvoie son id.
     *
     * @param array<int, array{0: Product, 1: int}> $lines
     */
    protected function orderAs(User $client, array $lines): int
    {
        return $this->actingAs($client, 'sanctum')
            ->postJson('/api/orders', [
                'order_type' => 'purchase',
                'items' => array_map(
                    fn ($line) => [
                        'product_id' => $line[0]->id,
                        'quantity' => $line[1],
                    ],
                    $lines
                ),
            ])
            ->assertCreated()
            ->json('order.id');
    }
}
