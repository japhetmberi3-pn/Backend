<?php

namespace Tests\Feature;

use App\Models\Order;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Historique de la pharmacie (espace pharmacien) et historique de 30 jours des commandes du client. */
class ShopHistoryTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Support\AppContext::use(\App\Support\AppContext::PHARMA);
    }

    private function h(): array
    {
        return $this->pharmaHeaders();
    }

    /** Commande passée sur PharmaConnect (en-tête X-App). */
    private function order(\App\Models\User $client, array $lines): int
    {
        return $this->as($client)->postJson('/api/orders', [
            'order_type' => 'purchase',
            'payment_method' => 'cash_on_delivery',
            'items' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'quantity' => $l[1]], $lines),
        ], $this->h())->assertCreated()->json('order.id') ?? $this->lastOrderId();
    }

    private function lastOrderId(): int
    {
        return (int) Order::max('id');
    }

    private function as(\App\Models\User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    public function test_l_historique_reunit_ventes_commandes_stock_et_caisse(): void
    {
        $seller = $this->seller();
        $doli = $this->productOf($seller, ['name' => 'Doliprane', 'price' => 1500, 'stock' => 20]);
        $client = $this->client(['name' => 'Awa']);

        $orderId = $this->order($client, [[$doli, 2]]);
        $this->travel(5)->minutes();
        $this->as($seller)->patchJson("/api/orders/{$orderId}/status", ['status' => 'confirmed'], $this->h())->assertOk();

        $this->as($seller)->postJson('/api/shop/cash/open', ['opening_float' => 5000], $this->h())->assertCreated();
        $this->as($seller)->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $doli->id, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_received' => 2000], $this->h())->assertCreated();

        $r = $this->as($seller)->getJson('/api/shop/history', $this->h())->assertOk();
        $titles = collect($r->json('events'))->pluck('title');
        $this->assertContains("Commande #{$orderId} reçue de Awa", $titles);
        $this->assertContains("Commande #{$orderId} confirmée", $titles);
        $this->assertContains('Ouverture de caisse', $titles);
        $this->assertTrue($titles->contains(fn ($t) => str_starts_with($t, 'Vente ')));
        $this->assertTrue($titles->contains(fn ($t) => str_starts_with($t, 'Doliprane : -')));
        $this->assertSame(1, $r->json('counts.caisse'));
        // Du plus récent au plus ancien.
        $dates = collect($r->json('events'))->pluck('at');
        $this->assertSame($dates->sortDesc()->values()->all(), $dates->all());

        // Filtres : type et produit.
        $stock = $this->as($seller)->getJson('/api/shop/history?type=stock&product_id=' . $doli->id, $this->h())->assertOk();
        $this->assertSame(['stock'], collect($stock->json('events'))->pluck('type')->unique()->values()->all());
        $this->assertSame(2, $stock->json('total')); // commande + vente au comptoir

        // Export Excel (CSV) avec en-tête.
        $csv = $this->as($seller)->get('/api/shop/history?format=csv', $this->h());
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('Date;Heure;Type;Événement', $csv->getContent());
    }

    public function test_une_pharmacie_ne_voit_jamais_l_historique_d_une_autre(): void
    {
        $mine = $this->seller();
        $other = $this->seller();
        $theirs = $this->productOf($other, ['name' => 'Produit concurrent', 'stock' => 10]);
        $this->order($this->client(), [[$theirs, 1]]);

        $r = $this->as($mine)->getJson('/api/shop/history?product_id=' . $theirs->id, $this->h())->assertOk();
        $this->assertSame(0, $r->json('total'));
        $all = $this->as($mine)->getJson('/api/shop/history', $this->h())->assertOk();
        $this->assertSame(0, $all->json('total'));

        $this->as($this->client())->getJson('/api/shop/history', $this->h())->assertNotFound();
        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::$personalAccessTokenModel::query()->delete();
        $this->flushHeaders()->withoutToken()->getJson('/api/shop/history', $this->h())->assertUnauthorized();
        $this->as($mine)->getJson('/api/shop/history?type=pirate&from=2026-13-40', $this->h())->assertUnprocessable();
    }

    public function test_l_export_neutralise_les_formules_excel(): void
    {
        $seller = $this->seller();
        $p = $this->productOf($seller, ['name' => '=HYPERLINK("http://pirate")', 'stock' => 5]);
        $this->order($this->client(['name' => '@SUM(1)']), [[$p, 1]]);

        $csv = $this->as($seller)->get('/api/shop/history?format=csv', $this->h())->getContent();
        $this->assertStringNotContainsString(';=HYPERLINK', $csv);
        $this->assertStringNotContainsString(';"=HYPERLINK', $csv);
    }

    public function test_le_client_garde_ses_commandes_terminees_30_jours(): void
    {
        $seller = $this->seller();
        $p = $this->productOf($seller, ['stock' => 50]);
        $client = $this->client();

        $done = $this->order($client, [[$p, 1]]);
        $active = $this->order($client, [[$p, 1]]);
        $this->as($seller)->patchJson("/api/orders/{$done}/status", ['status' => 'delivered'], $this->h())->assertOk();

        $ids = fn () => collect($this->as($client)->getJson('/api/orders', $this->h())->assertOk()->json())->pluck('id')->sort()->values()->all();
        $this->assertSame([$done, $active], $ids());

        // 31 jours plus tard : la commande terminée sort de l'historique du client.
        $this->travel(31)->days();
        $this->assertSame([$active], $ids()); // une commande en cours reste visible
        $this->as($client)->getJson("/api/orders/{$done}", $this->h())->assertForbidden();

        // Les données restent pour la pharmacie (stock, comptabilité).
        $this->assertNotNull(Order::find($done));
        $this->assertContains($done, collect($this->as($seller)->getJson('/api/orders', $this->h())->json())->pluck('id')->all());
    }
}
