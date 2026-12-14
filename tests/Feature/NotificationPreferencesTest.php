<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPush;
use App\Support\AppContext;
use Illuminate\Support\Facades\Http;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Cloche et réglages par catégorie, comme dans les grandes applications. */
class NotificationPreferencesTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        [$public, $private] = WebPush::generateVapidKeys();
        config(['services.webpush.public_key' => $public, 'services.webpush.private_key' => $private]);
        $this->withoutDefer();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function device(User $user, string $endpoint): void
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        PushSubscription::create([
            'user_id' => $user->id, 'endpoint' => $endpoint, 'endpoint_hash' => PushSubscription::hashOf($endpoint),
            'p256dh' => WebPush::b64e(WebPush::rawPublicKey($key)), 'auth' => WebPush::b64e(random_bytes(16)),
        ]);
    }

    private function order(User $client, $product): int
    {
        $this->as($client)->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $product->id, 'quantity' => 1]]], $this->pharmaHeaders())->assertCreated();

        return (int) \App\Models\Order::max('id');
    }

    public function test_reglages_par_categorie_selon_le_profil(): void
    {
        $client = $this->client();
        $keys = collect($this->as($client)->getJson('/api/notifications/preferences', $this->pharmaHeaders())->assertOk()->json('categories'))->pluck('key')->all();
        $this->assertSame(['orders', 'messages', 'support', 'announcements'], $keys); // pas de stock ni d'abonnement pour un client

        $seller = $this->seller();
        $cats = collect($this->as($seller)->getJson('/api/notifications/preferences', $this->pharmaHeaders())->json('categories'));
        $this->assertContains('stock', $cats->pluck('key')->all());
        $this->assertTrue($cats->every(fn ($c) => $c['push'] === true)); // tout activé par défaut

        $r = $this->as($seller)->putJson('/api/notifications/preferences', ['push' => ['stock' => false]], $this->pharmaHeaders())->assertOk();
        $this->assertFalse(collect($r->json('categories'))->firstWhere('key', 'stock')['push']);
        $this->as($seller)->putJson('/api/notifications/preferences', ['push' => ['pirate' => false]], $this->pharmaHeaders())->assertUnprocessable();
        $this->as($seller)->putJson('/api/notifications/preferences', ['push' => ['stock' => 'peut-être']], $this->pharmaHeaders())->assertUnprocessable();
    }

    public function test_une_categorie_coupee_n_envoie_plus_d_alerte_mais_reste_dans_la_cloche(): void
    {
        Http::fake(['*' => Http::response('', 201)]);
        $seller = $this->seller();
        $product = $this->productOf($seller, ['stock' => 20]);
        $this->device($seller, 'https://fcm.googleapis.com/fcm/send/pharmacien');

        $this->order($this->client(), $product);
        $this->assertCount(1, Http::recorded()); // alerte « Nouvelle commande »

        $this->as($seller)->putJson('/api/notifications/preferences', ['push' => ['orders' => false]], $this->pharmaHeaders())->assertOk();
        $this->order($this->client(), $product);
        $this->assertCount(1, Http::recorded()); // plus d'alerte…
        $this->assertSame(2, $seller->fresh()->notifications()->get()->where('data.type', 'new_order')->count()); // …mais bien dans la cloche
    }

    public function test_messages_coupes_et_panneau_de_la_cloche(): void
    {
        Http::fake(['*' => Http::response('', 201)]);
        $a = $this->client();
        $b = $this->seller();
        $this->device($b, 'https://fcm.googleapis.com/fcm/send/b');
        $this->as($b)->putJson('/api/notifications/preferences', ['push' => ['messages' => false]], $this->pharmaHeaders())->assertOk();
        $conversation = $this->as($a)->postJson('/api/conversations', ['seller_id' => $b->id], $this->pharmaHeaders())->assertSuccessful()->json('id')
            ?? \App\Models\Conversation::max('id');
        $this->as($a)->postJson("/api/conversations/{$conversation}/messages", ['message' => 'Bonjour'], $this->pharmaHeaders())->assertSuccessful();
        Http::assertNothingSent(); // messages coupés : aucune alerte

        $this->as($b)->putJson('/api/notifications/preferences', ['push' => ['messages' => true]], $this->pharmaHeaders())->assertOk();
        $this->as($a)->postJson("/api/conversations/{$conversation}/messages", ['message' => 'Toujours là ?'], $this->pharmaHeaders())->assertSuccessful();
        $this->assertCount(1, Http::recorded()); // réactivés : l'alerte part

        // Panneau de la cloche : 10 plus récentes, filtre non lues.
        $product = $this->productOf($b, ['stock' => 50]);
        for ($i = 0; $i < 12; $i++) {
            $this->order($a, $product);
        }
        $this->as($b)->patchJson('/api/notifications/' . $b->notifications()->latest()->first()->id . '/read', [], $this->pharmaHeaders())->assertOk();
        $r = $this->as($b)->getJson('/api/notifications?limit=10', $this->pharmaHeaders())->assertOk();
        $this->assertCount(10, $r->json('notifications'));
        $this->assertSame(12, $r->json('total'));
        $this->assertSame(11, $r->json('unread_count'));
        $unread = $this->as($b)->getJson('/api/notifications?unread=1', $this->pharmaHeaders())->assertOk();
        $this->assertCount(11, $unread->json('notifications'));
    }
}
