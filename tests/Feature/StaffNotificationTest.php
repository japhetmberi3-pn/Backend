<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffNotification;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffPushSubscription;
use App\Models\Backoffice\StaffUser;
use App\Models\User;
use App\Services\CounterSales;
use App\Services\WebPush;
use App\Support\AppContext;
use Illuminate\Support\Facades\Http;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Back-office : cloche, alertes sur l'appareil, réglages, et événements déclencheurs. */
class StaffNotificationTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        [$public, $private] = WebPush::generateVapidKeys();
        config(['services.webpush.public_key' => $public, 'services.webpush.private_key' => $private]);
        $this->withoutDefer();
        Http::fake(['*' => Http::response('', 201)]);
    }

    private function member(string $role, ?int $shopId = null): StaffUser
    {
        return tap(StaffUser::create(['name' => 'Agent ' . $role, 'email' => $role . uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => $shopId ? null : Role::where('slug', $role)->value('id')]), function ($s) use ($role, $shopId) {
            if ($shopId) {
                StaffPharmacy::create(['staff_user_id' => $s->id, 'shop_id' => $shopId, 'role_id' => Role::where('slug', $role)->value('id')]);
            }
        });
    }

    private function login(StaffUser $s): array
    {
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token'));
    }

    private function device(StaffUser $s, string $endpoint): void
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        StaffPushSubscription::create(['staff_user_id' => $s->id, 'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint), 'p256dh' => WebPush::b64e(WebPush::rawPublicKey($key)), 'auth' => WebPush::b64e(random_bytes(16))]);
    }

    private function pushedTo(string $endpoint): int
    {
        return count(Http::recorded(fn ($r) => $r->url() === $endpoint));
    }

    public function test_nouvelle_commande_et_ecart_de_caisse_previennent_l_officine_seulement(): void
    {
        $seller = $this->seller();
        $shopId = $seller->shop->id;
        $titulaire = $this->member('titulaire', $shopId);
        $caissier = $this->member('caissier', $shopId);
        $autre = $this->member('titulaire', $this->seller()->shop->id);
        $this->device($titulaire, 'https://fcm.googleapis.com/fcm/send/tit');

        // Commande passée par un client sur le site.
        $client = $this->client();
        $p = $this->productOf($seller, ['stock' => 10]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $p->id, 'quantity' => 1]]], $this->pharmaHeaders())->assertCreated();

        $n = StaffNotification::where('staff_user_id', $titulaire->id)->where('type', 'orders')->first();
        $this->assertNotNull($n);
        $this->assertStringStartsWith('Nouvelle commande #', $n->title);
        $this->assertSame("/admin/officine/{$shopId}/orders", $n->url);
        $this->assertSame(0, StaffNotification::where('staff_user_id', $autre->id)->count(), 'une autre officine ne voit rien');
        $this->assertSame(1, $this->pushedTo('https://fcm.googleapis.com/fcm/send/tit'));

        // Écart de caisse : titulaire (finances) prévenu, pas le caissier.
        CounterSales::open($seller->shop, ['id' => $seller->id, 'name' => 'Caisse', 'via' => 'site'], 5000, null);
        CounterSales::close($seller->shop, ['id' => $seller->id, 'name' => 'Jean', 'via' => 'site'], 4000, 'Billet manquant');
        $this->assertTrue(StaffNotification::where('staff_user_id', $titulaire->id)->where('type', 'cash')->where('message', 'like', '-1 000 FCFA%')->exists());
        $this->assertFalse(StaffNotification::where('staff_user_id', $caissier->id)->where('type', 'cash')->exists());
    }

    public function test_demande_d_assistance_previent_l_equipe_support(): void
    {
        $support = $this->member('support');
        $finance = $this->member('finance');
        $client = $this->client();
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum')->postJson('/api/support/tickets', ['subject' => 'Commande introuvable', 'category' => array_key_first(\App\Models\SupportTicket::CATEGORIES), 'message' => 'Je ne retrouve pas ma commande #12.'], $this->pharmaHeaders())->assertCreated();

        $this->assertTrue(StaffNotification::where('staff_user_id', $support->id)->where('type', 'support')->where('message', 'like', '%Commande introuvable%')->exists());
        $this->assertFalse(StaffNotification::where('staff_user_id', $finance->id)->exists());
    }

    public function test_cloche_reglages_et_isolation(): void
    {
        $me = $this->member('support');
        $other = $this->member('support');
        $mine = StaffNotification::create(['staff_user_id' => $me->id, 'type' => 'support', 'title' => 'A', 'message' => 'a', 'url' => '/admin/support']);
        StaffNotification::create(['staff_user_id' => $me->id, 'type' => 'support', 'title' => 'B', 'message' => 'b', 'url' => '/admin/support']);
        $theirs = StaffNotification::create(['staff_user_id' => $other->id, 'type' => 'support', 'title' => 'C', 'message' => 'c']);
        $h = $this->login($me);

        $this->getJson('/api/backoffice/me/notifications?limit=1', $h)->assertOk()->assertJsonCount(1, 'notifications')->assertJsonPath('unread_count', 2)->assertJsonPath('total', 2);
        $this->patchJson("/api/backoffice/me/notifications/{$mine->id}/read", [], $h)->assertOk();
        $this->getJson('/api/backoffice/me/notifications?unread=1', $h)->assertOk()->assertJsonCount(1, 'notifications');
        // On ne lit ni ne supprime celles d'un collègue.
        $this->patchJson("/api/backoffice/me/notifications/{$theirs->id}/read", [], $h)->assertOk();
        $this->deleteJson("/api/backoffice/me/notifications/{$theirs->id}", [], $h)->assertOk();
        $this->assertNull($theirs->fresh()->read_at);
        $this->postJson('/api/backoffice/me/notifications/read-all', [], $h)->assertOk();
        $this->assertSame(0, StaffNotification::where('staff_user_id', $me->id)->whereNull('read_at')->count());

        // Catégories selon le profil : équipe (pas de stock ni caisse) ; officine (pas d'abonnements).
        $keys = collect($this->getJson('/api/backoffice/me/notifications/preferences', $h)->assertOk()->json('categories'))->pluck('key')->all();
        $this->assertSame(['support', 'subscriptions', 'deliveries', 'crm', 'calls'], $keys);
        $tit = $this->member('titulaire', $this->seller()->shop->id);
        $th = $this->login($tit);
        $this->assertSame(['support', 'orders', 'stock', 'cash'], collect($this->getJson('/api/backoffice/me/notifications/preferences', $th)->json('categories'))->pluck('key')->all());
        $this->putJson('/api/backoffice/me/notifications/preferences', ['push' => ['subscriptions' => false]], $th)->assertStatus(422);

        // Alerte coupée : la notification reste dans la cloche, mais rien sur l'appareil.
        $h = $this->login($me);
        $this->putJson('/api/backoffice/me/notifications/preferences', ['push' => ['support' => false]], $h)->assertOk();
        $this->device($me, 'https://fcm.googleapis.com/fcm/send/me');
        \App\Services\StaffNotifier::toStaff($me->id, 'support', 'Test', 'msg', '/admin/support');
        $this->assertSame(0, $this->pushedTo('https://fcm.googleapis.com/fcm/send/me'));
        $this->assertSame(3, StaffNotification::where('staff_user_id', $me->id)->count());

        // Lien externe neutralisé.
        \App\Services\StaffNotifier::toStaff($me->id, 'support', 'X', 'y', 'https://pirate.example');
        $this->assertSame('/notifications', StaffNotification::where('staff_user_id', $me->id)->latest('id')->value('url'));
    }

    public function test_abonnement_de_l_appareil(): void
    {
        $me = $this->member('support');
        $h = $this->login($me);
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $sub = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => WebPush::b64e(WebPush::rawPublicKey($key)), 'auth' => WebPush::b64e(random_bytes(16))]];

        $this->getJson('/api/backoffice/me/push/key', $h)->assertOk()->assertJsonPath('enabled', true);
        $this->postJson('/api/backoffice/me/push/subscribe', $sub, $h)->assertCreated();
        $this->postJson('/api/backoffice/me/push/subscribe', ['endpoint' => 'http://pas-https.test'] + $sub, $h)->assertUnprocessable();
        $this->postJson('/api/backoffice/me/push/test', [], $h)->assertOk();
        $this->assertSame(1, $this->pushedTo('https://fcm.googleapis.com/fcm/send/abc'));
        $this->deleteJson('/api/backoffice/me/push/subscribe', ['endpoint' => $sub['endpoint']], $h)->assertOk();
        $this->assertSame(0, StaffPushSubscription::count());

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/backoffice/me/notifications', $this->backofficeHeaders())->assertUnauthorized();
    }
}
