<?php

namespace Tests\Feature;

use App\Models\StockMovement;
use App\Models\StockReport;
use App\Support\AppContext;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Rapport « état du stock » envoyé 24 h après une baisse de stock.
 */
class StockReportTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        AppContext::use(AppContext::PHARMA);
    }

    private function sell($client, $product, int $qty): void
    {
        $this->actingAs($client, 'sanctum')->postJson('/api/orders', [
            'order_type' => 'purchase',
            'payment_method' => 'cash_on_delivery',
            'items' => [['product_id' => $product->id, 'quantity' => $qty]],
        ], $this->pharmaHeaders())->assertCreated();
    }

    public function test_une_commande_enregistre_la_baisse_de_stock(): void
    {
        $product = $this->productOf($this->seller(), ['stock' => 10]);
        $this->sell($this->client(), $product, 3);

        $m = StockMovement::where('product_id', $product->id)->sole();
        $this->assertSame([10, 7, -3, 'commande'], [$m->old_stock, $m->new_stock, $m->change, $m->reason]);
    }

    public function test_rien_n_est_envoye_avant_24_heures(): void
    {
        $product = $this->productOf($this->seller(), ['stock' => 10]);
        $this->sell($this->client(), $product, 3);

        $this->travel(23)->hours();
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();

        $this->assertSame(0, StockReport::count());
        $this->assertNoStockEmail();
    }

    public function test_24_heures_apres_la_pharmacie_recoit_la_notification_sans_email(): void
    {
        $seller = $this->seller();
        $doliprane = $this->productOf($seller, ['name' => 'Doliprane', 'stock' => 10]);
        $amox = $this->productOf($seller, ['name' => 'Amoxicilline', 'stock' => 4]);
        $untouched = $this->productOf($seller, ['name' => 'Vitamine C', 'stock' => 0]);
        $client = $this->client();

        $this->sell($client, $doliprane, 3);
        $this->sell($client, $amox, 4);

        $this->travel(25)->hours();
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();

        $report = StockReport::sole();
        $this->assertSame($seller->id, $report->user_id);

        $lines = collect($report->lines)->keyBy('name');
        $this->assertSame(['start' => 4, 'out' => 4, 'current' => 0, 'state' => 'Rupture'], collect($lines['Amoxicilline'])->only(['start', 'out', 'current', 'state'])->all());
        $this->assertSame(['start' => 10, 'out' => 3, 'current' => 7, 'state' => 'En stock'], collect($lines['Doliprane'])->only(['start', 'out', 'current', 'state'])->all());
        $this->assertEqualsCanonicalizing(['Amoxicilline', 'Vitamine C'], collect($report->watch)->pluck('name')->all());

        // Message dans l'application.
        $notification = $seller->fresh()->notifications()->get()->where("data.type", "stock_report")->sole();
        $this->assertSame('stock_report', $notification->data['type']);
        $this->assertStringContainsString('2 produits ont baissé', $notification->data['message']);
        $this->assertStringContainsString('2 en rupture', $notification->data['message']);

        // Plus d'e-mail : le rapport passe uniquement par la notification.
        $this->assertNoStockEmail();

        // Pas de second envoi pour les mêmes mouvements.
        $this->travel(2)->hours();
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();
        $this->assertSame(1, StockReport::count());
        $this->assertSame(1, $this->stockNotifications($seller));
        $this->assertNoStockEmail();
    }

    public function test_le_rapport_arrive_aussi_sur_l_appareil_du_pharmacien(): void
    {
        [$public, $private] = \App\Services\WebPush::generateVapidKeys();
        config(['services.webpush.public_key' => $public, 'services.webpush.private_key' => $private]);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response('', 201)]);
        $this->withoutDefer();

        $seller = $this->seller();
        $this->sell($this->client(), $this->productOf($seller, ['stock' => 10]), 2);
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        \App\Models\PushSubscription::create([
            'user_id' => $seller->id,
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/pharmacien',
            'endpoint_hash' => \App\Models\PushSubscription::hashOf('https://fcm.googleapis.com/fcm/send/pharmacien'),
            'p256dh' => \App\Services\WebPush::b64e(\App\Services\WebPush::rawPublicKey($key)),
            'auth' => \App\Services\WebPush::b64e(random_bytes(16)),
        ]);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response('', 201)]);

        $this->travel(25)->hours();
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();

        $this->assertNoStockEmail();
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request->url() === 'https://fcm.googleapis.com/fcm/send/pharmacien');
    }

    public function test_une_hausse_seule_ne_declenche_pas_de_rapport(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller, ['stock' => 2]);

        $this->actingAs($seller, 'sanctum')
            ->putJson("/api/products/{$product->id}", ['stock' => 20], $this->pharmaHeaders())
            ->assertOk();

        $this->assertSame('ajustement', StockMovement::sole()->reason);

        $this->travel(30)->hours();
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();
        $this->assertSame(0, StockReport::count());
    }

    /** Rapports de stock reçus (la vente du test notifie aussi « Nouvelle commande »). */
    private function stockNotifications($seller): int
    {
        return $seller->fresh()->notifications()->get()->where('data.type', 'stock_report')->count();
    }

    /** Seuls les e-mails de commande partent : plus aucun e-mail de rapport de stock. */
    private function assertNoStockEmail(): void
    {
        Mail::assertNotSent(fn (\Illuminate\Mail\Mailable $mail) => ! $mail instanceof \App\Mail\OrderPlacedMail);
    }
}
