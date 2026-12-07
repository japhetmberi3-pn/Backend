<?php

namespace Tests\Feature;

use App\Mail\StockReportMail;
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
        Mail::assertNotSent(StockReportMail::class);
    }

    public function test_24_heures_apres_la_pharmacie_recoit_la_notification_et_l_email(): void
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
        $this->assertNotNull($report->emailed_at);

        $lines = collect($report->lines)->keyBy('name');
        $this->assertSame(['start' => 4, 'out' => 4, 'current' => 0, 'state' => 'Rupture'], collect($lines['Amoxicilline'])->only(['start', 'out', 'current', 'state'])->all());
        $this->assertSame(['start' => 10, 'out' => 3, 'current' => 7, 'state' => 'En stock'], collect($lines['Doliprane'])->only(['start', 'out', 'current', 'state'])->all());
        $this->assertEqualsCanonicalizing(['Amoxicilline', 'Vitamine C'], collect($report->watch)->pluck('name')->all());

        // Message dans l'application.
        $notification = $seller->fresh()->notifications()->sole();
        $this->assertSame('stock_report', $notification->data['type']);
        $this->assertStringContainsString('2 produits ont baissé', $notification->data['message']);
        $this->assertStringContainsString('2 en rupture', $notification->data['message']);

        // E-mail avec l'état du stock.
        Mail::assertSent(StockReportMail::class, function (StockReportMail $mail) use ($seller) {
            $html = $mail->render();

            return $mail->hasTo($seller->email)
                && str_contains($mail->envelope()->subject, '2 produits en rupture')
                && str_contains($html, 'Doliprane')
                && str_contains($html, 'Vitamine C');
        });

        // Pas de second envoi pour les mêmes mouvements.
        $this->travel(2)->hours();
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();
        $this->assertSame(1, StockReport::count());
        Mail::assertSent(StockReportMail::class, 1);
    }

    public function test_un_email_en_echec_est_renvoye_au_passage_suivant(): void
    {
        $seller = $this->seller();
        $this->sell($this->client(), $this->productOf($seller, ['stock' => 10]), 2);
        $this->travel(25)->hours();

        // Vrai mailer, mais serveur injoignable : l'envoi échoue comme quand Gmail est indisponible.
        (new \Illuminate\Mail\MailServiceProvider($this->app))->register();
        Mail::clearResolvedInstances();
        config([
            'mail.mailers.injoignable' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1],
            'mail.default' => 'injoignable',
        ]);
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();

        $report = StockReport::sole();
        $this->assertNull($report->emailed_at);
        $this->assertSame(1, $report->attempts);
        $this->assertSame(1, $seller->fresh()->notifications()->count());

        Mail::clearResolvedInstances();
        Mail::fake();
        $this->artisan('stock:report', ['--app' => 'pharmaconnect'])->assertSuccessful();

        $this->assertNotNull($report->fresh()->emailed_at);
        $this->assertSame(1, $seller->fresh()->notifications()->count()); // pas de notification en double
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
}
