<?php

namespace Tests\Feature;

use App\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\CreatesShopData;
use Tests\TestCase;

/**
 * Page « Avis » : chacun ne voit que son périmètre, et seuls l'auteur ou un admin suppriment.
 */
class ReviewScopeTest extends TestCase
{
    use RefreshDatabase, CreatesShopData;

    private function review($user, $product, int $rating): Review
    {
        return Review::create(['user_id' => $user->id, 'product_id' => $product->id, 'rating' => $rating, 'comment' => "Note {$rating}"]);
    }

    public function test_chaque_role_ne_voit_que_son_perimetre(): void
    {
        $sellerA = $this->seller();
        $sellerB = $this->seller();
        $productA = $this->productOf($sellerA);
        $productB = $this->productOf($sellerB, ['name' => 'Autre']);
        $alice = $this->client();
        $bob = $this->client();

        $this->review($alice, $productA, 5);
        $this->review($alice, $productB, 2);
        $this->review($bob, $productA, 4);

        $ids = fn ($user) => collect($this->actingAs($user, 'sanctum')->getJson('/api/reviews')->assertOk()->json('reviews'))->pluck('comment')->sort()->values()->all();

        $this->assertSame(['Note 2', 'Note 5'], $ids($alice));                 // client : ses avis
        $this->assertSame(['Note 4', 'Note 5'], $ids($sellerA));               // pharmacie : avis sur ses produits
        $this->assertSame(['Note 2'], $ids($sellerB));
        $this->assertSame(['Note 2', 'Note 4', 'Note 5'], $ids($this->admin())); // admin : tout

        $this->actingAs($sellerA, 'sanctum')->getJson('/api/reviews')
            ->assertJsonPath('stats.count', 2)
            ->assertJsonPath('stats.average', 4.5)
            ->assertJsonPath('stats.distribution.5', 1);
    }

    public function test_filtre_par_note(): void
    {
        $product = $this->productOf($this->seller());
        $client = $this->client();
        $this->review($client, $product, 1);

        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/reviews?rating=1')->assertJsonCount(1, 'reviews');
        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/reviews?rating=6')->assertUnprocessable();
    }

    public function test_seuls_l_auteur_et_l_admin_suppriment_un_avis(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);
        $author = $this->client();
        $review = $this->review($author, $product, 1);

        $this->deleteJson("/api/reviews/{$review->id}")->assertUnauthorized();
        $this->actingAs($this->client(), 'sanctum')->deleteJson("/api/reviews/{$review->id}")->assertForbidden();
        // La pharmacie ne peut pas effacer un avis négatif sur son propre produit.
        $this->actingAs($seller, 'sanctum')->deleteJson("/api/reviews/{$review->id}")->assertForbidden();
        $this->assertModelExists($review);

        $this->actingAs($author, 'sanctum')->deleteJson("/api/reviews/{$review->id}")->assertOk();
        $this->assertModelMissing($review);

        $other = $this->review($this->client(), $product, 3);
        $this->actingAs($this->admin(), 'sanctum')->deleteJson("/api/reviews/{$other->id}")->assertOk();
        $this->assertModelMissing($other);
    }
}
