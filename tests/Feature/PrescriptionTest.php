<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderPrescription;
use App\Models\User;
use App\Support\AppContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Ordonnance : envoi par le client, lecture réservée, vérification par la pharmacie, effacement après délai. */
class PrescriptionTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        Storage::fake('local');
    }

    private function as(User $u)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function order(User $client, User $seller): int
    {
        $product = $this->productOf($seller, ['stock' => 10]);

        return $this->as($client)->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery',
            'items' => [['product_id' => $product->id, 'quantity' => 1]]], $this->pharmaHeaders())->assertCreated()->json('order.id');
    }

    public function test_envoi_lecture_et_verification(): void
    {
        $client = $this->client();
        $seller = $this->seller();
        $id = $this->order($client, $seller);
        $file = UploadedFile::fake()->image('ordo.jpg', 800, 1000);

        // Un autre client ne peut ni envoyer ni lire.
        $other = $this->client();
        $this->as($other)->post("/api/orders/{$id}/prescription", ['file' => $file], $this->pharmaHeaders() + ['Accept' => 'application/json'])->assertNotFound();

        $this->as($client)->post("/api/orders/{$id}/prescription", ['file' => UploadedFile::fake()->create('x.exe', 10)], $this->pharmaHeaders() + ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($client)->post("/api/orders/{$id}/prescription", ['file' => $file], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('prescription.status', 'pending')->assertJsonMissingPath('prescription.path');
        $p = OrderPrescription::sole();
        Storage::disk('local')->assertExists($p->path);
        $this->assertStringStartsWith('pharmaconnect/prescriptions/', $p->path);
        $this->assertSame(1, $seller->notifications()->where('type', \App\Notifications\PrescriptionReceivedNotification::class)->count());

        $this->as($other)->get("/api/orders/{$id}/prescription", $this->pharmaHeaders())->assertNotFound();
        $this->as($seller)->get("/api/orders/{$id}/prescription", $this->pharmaHeaders())->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->as($client)->getJson("/api/orders/{$id}", $this->pharmaHeaders())->assertJsonPath('prescription_info.status', 'pending');

        // Le client ne se valide pas lui-même ; un refus exige un motif.
        $this->as($client)->patchJson("/api/orders/{$id}/prescription", ['status' => 'accepted'], $this->pharmaHeaders())->assertForbidden();
        $this->as($seller)->patchJson("/api/orders/{$id}/prescription", ['status' => 'rejected'], $this->pharmaHeaders())->assertStatus(422);
        $this->as($seller)->patchJson("/api/orders/{$id}/prescription", ['status' => 'rejected', 'reason' => 'Ordonnance illisible'], $this->pharmaHeaders())->assertOk();
        $this->assertSame('Ordonnance illisible', $p->fresh()->rejection_reason);

        // Nouvelle photo : l'ancienne est effacée, retour en attente ; une fois acceptée, plus de remplacement.
        $old = $p->path;
        $this->as($client)->post("/api/orders/{$id}/prescription", ['file' => UploadedFile::fake()->create('o.pdf', 100, 'application/pdf')], $this->pharmaHeaders() + ['Accept' => 'application/json'])->assertCreated();
        Storage::disk('local')->assertMissing($old);
        $this->as($seller)->patchJson("/api/orders/{$id}/prescription", ['status' => 'accepted'], $this->pharmaHeaders())->assertOk();
        $this->assertSame(1, $client->notifications()->where('type', \App\Notifications\PrescriptionReviewedNotification::class)->where('data->status', 'accepted')->count());
        $this->as($client)->post("/api/orders/{$id}/prescription", ['file' => $file], $this->pharmaHeaders() + ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_effacement_apres_le_delai(): void
    {
        $client = $this->client();
        $seller = $this->seller();
        $id = $this->order($client, $seller);
        $this->as($client)->post("/api/orders/{$id}/prescription", ['file' => UploadedFile::fake()->image('o.png')], $this->pharmaHeaders() + ['Accept' => 'application/json'])->assertCreated();
        $p = OrderPrescription::sole();

        $this->artisan('prescriptions:purge')->assertSuccessful();
        Storage::disk('local')->assertExists($p->path); // commande encore ouverte

        Order::whereKey($id)->update(['status' => 'delivered', 'updated_at' => now()->subDays(31)]);
        $this->artisan('prescriptions:purge')->assertSuccessful();
        Storage::disk('local')->assertMissing($p->path);
        $this->assertNull($p->fresh()->path);
        $this->assertNotNull($p->fresh()->purged_at);
        $this->as($seller)->get("/api/orders/{$id}/prescription", $this->pharmaHeaders())->assertNotFound();
        $this->as($seller)->getJson("/api/orders/{$id}", $this->pharmaHeaders())->assertJsonPath('prescription_info.available', false);
    }
}
