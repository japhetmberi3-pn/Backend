<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\OrderReceiptPdf;
use App\Support\AppContext;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Reçu PDF (mPDF) et numéro de suivi des commandes PharmaConnect.
 */
class OrderReceiptTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        AppContext::use(AppContext::PHARMA);
    }

    private function placeOrder($client, $product): Order
    {
        $id = $this->actingAs($client, 'sanctum')->postJson('/api/orders', [
            'order_type' => 'purchase',
            'payment_method' => 'cash_on_delivery',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ], $this->pharmaHeaders())->assertCreated()->json('order.id');

        return Order::findOrFail($id);
    }

    public function test_chaque_commande_recoit_un_numero_de_suivi_unique(): void
    {
        $client = $this->client();
        $product = $this->productOf($this->seller());

        $a = $this->placeOrder($client, $product);
        $b = $this->placeOrder($client, $product);

        $this->assertMatchesRegularExpression('/^PC-\d{4}-[A-HJKMNP-Z2-9]{6}$/', $a->tracking_number);
        $this->assertNotSame($a->tracking_number, $b->tracking_number);

        $this->actingAs($client, 'sanctum')
            ->getJson("/api/orders/{$a->id}", $this->pharmaHeaders())
            ->assertJsonPath('tracking_number', $a->tracking_number);
    }

    public function test_le_client_telecharge_le_recu_pdf_de_sa_commande(): void
    {
        $client = $this->client();
        $order = $this->placeOrder($client, $this->productOf($this->seller()));

        $response = $this->actingAs($client, 'sanctum')
            ->get("/api/orders/{$order->id}/receipt?download=1", $this->pharmaHeaders())
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('attachment; filename="recu-' . $order->tracking_number . '.pdf"', $response->headers->get('Content-Disposition'));
    }

    public function test_le_recu_contient_le_numero_de_suivi_et_les_montants(): void
    {
        $order = $this->placeOrder($this->client(), $this->productOf($this->seller(), ['name' => 'Doliprane 1000', 'price' => 1500]));
        $data = app(OrderReceiptPdf::class)->data($order->load(['user', 'items.product.shop']));

        $this->assertSame($order->tracking_number, $data['tracking']);
        $this->assertSame('Doliprane 1000', $data['items'][0]['name']);
        $this->assertSame('3 000 FCFA', $data['total']);
        $this->assertSame('Reste à payer à la remise', $data['dueLabel']);
        $this->assertSame('PharmaConnect', $data['brand']);
    }

    public function test_un_autre_client_ou_une_autre_pharmacie_n_y_a_pas_acces(): void
    {
        $order = $this->placeOrder($this->client(), $this->productOf($this->seller()));

        $this->actingAs($this->client(), 'sanctum')
            ->get("/api/orders/{$order->id}/receipt", $this->pharmaHeaders())
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $this->actingAs($this->seller(), 'sanctum')
            ->get("/api/orders/{$order->id}/receipt", $this->pharmaHeaders())
            ->assertForbidden();
    }

    public function test_la_pharmacie_et_l_admin_y_ont_acces(): void
    {
        $seller = $this->seller();
        $order = $this->placeOrder($this->client(), $this->productOf($seller));

        $this->actingAs($seller, 'sanctum')
            ->get("/api/orders/{$order->id}/receipt", $this->pharmaHeaders())
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->app['auth']->forgetGuards();

        $this->actingAs($this->admin(), 'sanctum')
            ->get("/api/orders/{$order->id}/receipt", $this->pharmaHeaders())
            ->assertOk();
    }

    public function test_le_lien_signe_ouvre_le_pdf_dans_un_onglet_sans_jeton(): void
    {
        $client = $this->client();
        $order = $this->placeOrder($client, $this->productOf($this->seller()));

        $url = $this->actingAs($client, 'sanctum')
            ->getJson("/api/orders/{$order->id}/receipt-link", $this->pharmaHeaders())
            ->assertOk()
            ->json('url');
        $this->assertStringContainsString('app=pharmaconnect', $url);

        $this->app['auth']->forgetGuards();
        AppContext::use(AppContext::SHOPX); // l'onglet n'envoie pas X-App : seul le lien choisit la base

        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('inline; filename="recu-' . $order->tracking_number . '.pdf"', $response->headers->get('Content-Disposition'));

        // Lien modifié (autre utilisateur) ou expiré : refusé.
        $this->get(str_replace('u=' . $client->id, 'u=' . ($client->id + 1), $url))->assertForbidden();
        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_l_apercu_du_modele_reprend_le_recu_avant_impression(): void
    {
        $client = $this->client();
        $order = $this->placeOrder($client, $this->productOf($this->seller(), ['name' => '<b>Doliprane</b>', 'price' => 1500]));

        $preview = $this->actingAs($client, 'sanctum')
            ->getJson("/api/orders/{$order->id}/receipt-preview", $this->pharmaHeaders())
            ->assertOk()
            ->assertJsonPath('tracking_number', $order->tracking_number)
            ->json('html');

        $this->assertStringContainsString($order->tracking_number, $preview);
        $this->assertStringContainsString('3 000 FCFA', $preview);
        $this->assertStringContainsString('&lt;b&gt;Doliprane&lt;/b&gt;', $preview); // données échappées
        $this->assertStringNotContainsString('<b>Doliprane</b>', $preview);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->client(), 'sanctum')
            ->getJson("/api/orders/{$order->id}/receipt-preview", $this->pharmaHeaders())
            ->assertForbidden();
    }

    public function test_pas_de_lien_pour_la_commande_d_un_autre(): void
    {
        $order = $this->placeOrder($this->client(), $this->productOf($this->seller()));
        $this->app['auth']->forgetGuards();

        $this->actingAs($this->client(), 'sanctum')
            ->getJson("/api/orders/{$order->id}/receipt-link", $this->pharmaHeaders())
            ->assertForbidden();
    }

    public function test_sans_connexion_pas_de_recu(): void
    {
        $order = $this->placeOrder($this->client(), $this->productOf($this->seller()));
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/orders/{$order->id}/receipt", $this->pharmaHeaders())->assertUnauthorized();
    }
}
