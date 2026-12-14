<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserHistory;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Historique personnel façon Google : enregistrement, recherche, effacement, 30 jours. */
class UserHistoryTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function list(User $user, string $query = ''): array
    {
        return $this->as($user)->getJson('/api/history' . $query, $this->pharmaHeaders())->assertOk()->json();
    }

    public function test_recherches_consultations_et_commandes_sont_enregistrees(): void
    {
        $seller = $this->seller();
        $doli = $this->productOf($seller, ['name' => 'Doliprane 1000 mg', 'stock' => 10]);
        $client = $this->client();
        $h = $this->pharmaHeaders();

        $this->as($client)->postJson('/api/history', ['type' => 'search', 'q' => '  doliprane  '], $h)->assertCreated();
        $this->as($client)->postJson('/api/history', ['type' => 'product', 'id' => $doli->id], $h)->assertCreated();
        $this->as($client)->postJson('/api/history', ['type' => 'product', 'id' => $doli->id], $h)->assertCreated(); // même jour : pas de doublon
        $this->as($client)->postJson('/api/history', ['type' => 'pharmacy', 'id' => $seller->shop->id], $h)->assertCreated();
        $this->as($client)->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $doli->id, 'quantity' => 2]]], $h)->assertCreated();

        $r = $this->list($client);
        $this->assertSame(4, $r['total']);
        $byType = collect($r['items'])->keyBy('type');
        $this->assertSame('doliprane', $byType['search']['label']);
        $this->assertSame('/recherche?q=doliprane', $byType['search']['url']);
        $this->assertSame(['Doliprane 1000 mg', "/produits/{$doli->id}"], [$byType['product']['label'], $byType['product']['url']]);
        $this->assertSame("/pharmacies/{$seller->shop->id}", $byType['pharmacy']['url']);
        $this->assertStringStartsWith('Commande #', $byType['order']['label']);
        $this->assertStringContainsString('2 produits', $byType['order']['label']);
        $this->assertSame('order', $r['items'][0]['type']); // le plus récent en premier
        $this->assertSame(30, $r['retention_days']);

        // Recherche dans l'historique et filtre par type.
        $this->assertSame(1, $this->list($client, '?q=1000')['total']);
        $this->assertSame(['product'], collect($this->list($client, '?type=product')['items'])->pluck('type')->all());
    }

    public function test_effacer_une_entree_un_jour_ou_tout_et_isolation(): void
    {
        $client = $this->client();
        $other = $this->client();
        $h = $this->pharmaHeaders();
        foreach (['a', 'b', 'c'] as $q) {
            $this->as($client)->postJson('/api/history', ['type' => 'search', 'q' => $q], $h)->assertCreated();
        }
        $this->as($other)->postJson('/api/history', ['type' => 'search', 'q' => 'secret'], $h)->assertCreated();
        $otherId = UserHistory::where('user_id', $other->id)->value('id');

        // On ne voit ni n'efface jamais l'historique d'un autre.
        $this->assertSame(3, $this->list($client)['total']);
        $this->as($client)->deleteJson("/api/history/{$otherId}", [], $h)->assertOk();
        $this->assertSame(1, UserHistory::where('user_id', $other->id)->count());

        $first = $this->list($client)['items'][0]['id'];
        $this->as($client)->deleteJson("/api/history/{$first}", [], $h)->assertOk();
        $this->assertSame(2, $this->list($client)['total']);

        $this->as($client)->deleteJson('/api/history?day=' . now()->subDays(3)->toDateString() . '&tz=0', [], $h)->assertJsonPath('deleted', 0);
        $this->as($client)->deleteJson('/api/history?day=' . now()->toDateString() . '&tz=0', [], $h)->assertJsonPath('deleted', 2);

        $this->as($client)->postJson('/api/history', ['type' => 'search', 'q' => 'd'], $h);
        $this->as($client)->deleteJson('/api/history', [], $h)->assertOk();
        $this->assertSame(0, $this->list($client)['total']);
        $this->assertSame(1, UserHistory::where('user_id', $other->id)->count());
    }

    public function test_suppression_apres_30_jours(): void
    {
        $client = $this->client();
        $h = $this->pharmaHeaders();
        $this->as($client)->postJson('/api/history', ['type' => 'search', 'q' => 'ancien'], $h)->assertCreated();
        $this->assertSame(1, $this->list($client)['total']);

        // 31 jours plus tard : invisible, puis supprimé par la tâche quotidienne.
        $this->travel(31)->days();
        $this->assertSame(0, $this->list($client)['total']);
        $this->artisan('history:purge', ['--app' => 'pharmaconnect'])->assertSuccessful();
        $this->assertSame(0, UserHistory::count());
    }

    public function test_entrees_invalides_ou_invisibles_refusees(): void
    {
        $client = $this->client();
        $h = $this->pharmaHeaders();
        $seller = $this->seller();
        $hidden = $this->productOf($seller, ['name' => 'Archivé']);
        $hidden->forceFill(['archived_at' => now()])->save();

        $this->as($client)->postJson('/api/history', ['type' => 'product', 'id' => $hidden->id], $h)->assertOk()->assertJsonPath('recorded', false);
        $this->as($client)->postJson('/api/history', ['type' => 'product', 'id' => 999999], $h)->assertOk()->assertJsonPath('recorded', false);
        $this->as($client)->postJson('/api/history', ['type' => 'order', 'id' => 1], $h)->assertUnprocessable();
        $this->as($client)->postJson('/api/history', ['type' => 'search', 'q' => str_repeat('x', 101)], $h)->assertUnprocessable();
        $this->as($client)->postJson('/api/history', ['type' => 'search', 'q' => '   '], $h)->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/history', $h)->assertUnauthorized();
    }
}
