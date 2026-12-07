<?php

namespace Tests\Feature;

use App\Support\AppContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Photos des produits et des profils (PharmaConnect).
 */
class ImagesTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        AppContext::use(AppContext::PHARMA);
    }

    public function test_la_pharmacie_choisit_la_photo_de_son_produit(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);

        $res = $this->actingAs($seller, 'sanctum')
            ->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('doliprane.jpg', 600, 600)], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertOk();

        $path = $product->fresh()->image;
        $this->assertStringStartsWith('pharmaconnect/product-images/', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertStringEndsWith('/storage/' . $path, $res->json('product.image_url'));

        // Visible publiquement dans la fiche produit.
        $this->getJson("/api/products/{$product->id}", $this->pharmaHeaders())
            ->assertJsonPath('image_url', $res->json('product.image_url'));

        // Remplacer : l'ancienne est supprimée.
        $this->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('b.png', 300, 300)], $this->pharmaHeaders() + ['Accept' => 'application/json'])->assertOk();
        Storage::disk('public')->assertMissing($path);

        // Retirer.
        $new = $product->fresh()->image;
        $this->deleteJson("/api/products/{$product->id}/image", [], $this->pharmaHeaders())->assertOk()->assertJsonPath('product.image_url', null);
        Storage::disk('public')->assertMissing($new);
    }

    public function test_une_autre_pharmacie_ou_un_client_ne_peut_pas_changer_la_photo(): void
    {
        $product = $this->productOf($this->seller());

        $this->actingAs($this->seller(), 'sanctum')
            ->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('x.jpg', 200, 200)], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $this->actingAs($this->client(), 'sanctum')
            ->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('x.jpg', 200, 200)], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertNull($product->fresh()->image);
    }

    public function test_seules_les_vraies_images_sont_acceptees(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);
        $headers = $this->pharmaHeaders() + ['Accept' => 'application/json'];

        $this->actingAs($seller, 'sanctum');
        $this->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->create('x.svg', 10, 'image/svg+xml')], $headers)->assertUnprocessable();
        $this->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->create('x.php', 10, 'image/jpeg')], $headers)->assertUnprocessable();
        $this->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('big.jpg', 800, 800)->size(5000)], $headers)->assertUnprocessable();
    }

    public function test_supprimer_le_produit_supprime_sa_photo(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);

        $this->actingAs($seller, 'sanctum')
            ->post("/api/products/{$product->id}/image", ['image' => UploadedFile::fake()->image('a.jpg', 300, 300)], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertOk();
        $path = $product->fresh()->image;

        $this->deleteJson("/api/products/{$product->id}", [], $this->pharmaHeaders())->assertOk();
        Storage::disk('public')->assertMissing($path);
    }

    public function test_photo_de_profil_avec_son_url(): void
    {
        $user = $this->client();

        $res = $this->actingAs($user, 'sanctum')
            ->post('/api/profile/photo', ['profile_photo' => UploadedFile::fake()->image('moi.jpg', 400, 400)], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertStringStartsWith('pharmaconnect/profile-photos/', $res->json('profile_photo'));
        $this->assertSame($res->json('profile_photo_url'), $res->json('user.profile_photo_url'));

        $this->getJson('/api/user', $this->pharmaHeaders())->assertJsonPath('user.profile_photo_url', $res->json('profile_photo_url'));

        $this->deleteJson('/api/profile/photo', [], $this->pharmaHeaders())->assertOk()->assertJsonPath('user.profile_photo_url', null);
    }
}
