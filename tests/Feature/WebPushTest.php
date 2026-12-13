<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPush;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Notifications sur l'appareil (Web Push) : chiffrement, VAPID, abonnements et envois. */
class WebPushTest extends PharmaTestCase
{
    use CreatesShopData;

    /** Navigateur simulé : [clé privée, clé publique brute, secret auth]. */
    private array $browser;

    protected function setUp(): void
    {
        parent::setUp();
        [$public, $private] = WebPush::generateVapidKeys();
        config(['services.webpush.public_key' => $public, 'services.webpush.private_key' => $private, 'services.webpush.subject' => 'mailto:test@pharmaconnect.cg']);
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->browser = [$key, WebPush::rawPublicKey($key), random_bytes(16)];
        $this->withoutDefer();
    }

    /** Déchiffre comme le ferait le navigateur (RFC 8291). */
    private function decrypt(string $body): string
    {
        [$uaPrivate, $uaPublic, $auth] = $this->browser;
        $salt = substr($body, 0, 16);
        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $this->assertSame(65, ord($body[20]));
        $asPublic = substr($body, 21, 65);
        $shared = openssl_pkey_derive(WebPush::publicKeyPem($asPublic), $uaPrivate, 32);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $data = substr($body, 86);
        $plain = openssl_decrypt(substr($data, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($data, -16));
        $this->assertNotFalse($plain, 'déchiffrement impossible');
        $this->assertSame("\x02", substr($plain, -1));

        return substr($plain, 0, -1);
    }

    private function subscribe(User $user, string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc123'): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'sanctum')->postJson('/api/push/subscriptions', [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => WebPush::b64e($this->browser[1]), 'auth' => WebPush::b64e($this->browser[2])],
            'device' => 'Chrome sur Android',
        ])->assertCreated();
    }

    /** @return array<int, array> messages reçus par le « navigateur » */
    private function received(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => json_decode($this->decrypt($pair[0]->body()), true))->all();
    }

    public function test_chiffrement_rfc8291_dechiffrable_par_le_navigateur(): void
    {
        $body = WebPush::encrypt('{"title":"Bonjour é"}', $this->browser[1], $this->browser[2]);
        $this->assertSame('{"title":"Bonjour é"}', $this->decrypt($body));
        // Deux envois du même message ne se ressemblent pas (sel et clé éphémère aléatoires).
        $this->assertNotSame($body, WebPush::encrypt('{"title":"Bonjour é"}', $this->browser[1], $this->browser[2]));
    }

    public function test_signature_vapid_valide(): void
    {
        $header = WebPush::vapidHeader('https://fcm.googleapis.com/fcm/send/abc', 1_000_000);
        $this->assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header);
        preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header, $m);
        $claims = json_decode(WebPush::b64d($m[2]), true);
        $this->assertSame(['aud' => 'https://fcm.googleapis.com', 'exp' => 1_000_000 + 43200, 'sub' => 'mailto:test@pharmaconnect.cg'], $claims);

        // Signature r||s → DER, vérifiée avec la clé publique VAPID.
        $raw = WebPush::b64d($m[3]);
        $this->assertSame(64, strlen($raw));
        $int = fn ($b) => ($b = ltrim($b, "\0")) !== '' && ord($b[0]) > 0x7f ? "\0" . $b : ($b === '' ? "\0" : $b);
        [$r, $s] = [$int(substr($raw, 0, 32)), $int(substr($raw, 32))];
        $der = "\x30" . chr(4 + strlen($r) + strlen($s)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
        $this->assertSame(1, openssl_verify($m[1] . '.' . $m[2], $der, WebPush::publicKeyPem(WebPush::b64d($m[4])), OPENSSL_ALGO_SHA256));

        $this->expectException(\RuntimeException::class);
        WebPush::vapidHeader('http://pirate.local/x');
    }

    public function test_abonnement_desabonnement_et_validation(): void
    {
        $client = $this->client();
        $this->getJson('/api/push/key')->assertUnauthorized();
        $this->actingAs($client, 'sanctum')->getJson('/api/push/key')->assertOk()->assertJsonPath('public_key', config('services.webpush.public_key'))->assertJsonPath('enabled', true);

        $this->subscribe($client);
        $this->subscribe($client); // même appareil : pas de doublon
        $this->assertSame(1, PushSubscription::count());

        // Le même appareil passe à un autre compte : l'ancien compte ne reçoit plus rien.
        $other = $this->client();
        $this->subscribe($other);
        $this->assertSame([$other->id], PushSubscription::pluck('user_id')->all());

        $bad = ['endpoint' => 'http://pas-https.local/x', 'keys' => ['p256dh' => 'abc', 'auth' => 'def']];
        $this->actingAs($other, 'sanctum')->postJson('/api/push/subscriptions', $bad)->assertUnprocessable();
        $this->actingAs($other, 'sanctum')->postJson('/api/push/subscriptions', ['endpoint' => 'https://fcm.googleapis.com/x', 'keys' => ['p256dh' => WebPush::b64e(random_bytes(10)), 'auth' => WebPush::b64e(random_bytes(16))]])->assertUnprocessable();

        $this->actingAs($other, 'sanctum')->deleteJson('/api/push/subscriptions', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123'])->assertOk();
        $this->assertSame(0, PushSubscription::count());

        config(['services.webpush.private_key' => null]);
        $this->actingAs($other, 'sanctum')->getJson('/api/push/key')->assertJsonPath('enabled', false);
        $this->subscribeFails($other);
    }

    private function subscribeFails(User $user): void
    {
        $this->actingAs($user, 'sanctum')->postJson('/api/push/subscriptions', ['endpoint' => 'https://fcm.googleapis.com/y', 'keys' => ['p256dh' => WebPush::b64e($this->browser[1]), 'auth' => WebPush::b64e($this->browser[2])]])->assertStatus(503);
    }

    public function test_nouvelle_commande_et_suivi_arrivent_sur_les_appareils(): void
    {
        Http::fake(['*' => Http::response('', 201)]);
        $seller = $this->seller();
        $client = $this->client(['name' => 'Awa']);
        $product = $this->productOf($seller, ['price' => 1000]);
        $this->subscribe($seller, 'https://fcm.googleapis.com/fcm/send/pharmacien');

        $orderId = $this->orderAs($client, [[$product, 2]]);
        $push = $this->received();
        $this->assertCount(1, $push);
        $this->assertSame('Nouvelle commande', $push[0]['title']);
        $this->assertSame("Commande #{$orderId} de Awa : 1 produit à préparer.", $push[0]['body']);
        $this->assertSame('/pharmacie/commandes', $push[0]['url']);
        $request = Http::recorded()[0][0];
        $this->assertSame('aes128gcm', $request->header('Content-Encoding')[0]);
        $this->assertStringStartsWith('vapid t=', $request->header('Authorization')[0]);
        // La notification apparaît aussi dans la cloche du pharmacien.
        $this->assertSame('new_order', $seller->notifications()->first()->data['type']);

        // Le pharmacien confirme : le client est prévenu sur son appareil.
        $this->subscribe($client, 'https://updates.push.services.mozilla.com/wpush/v2/client');
        $this->app['auth']->forgetGuards();
        $this->actingAs($seller, 'sanctum')->patchJson("/api/orders/{$orderId}/status", ['status' => 'confirmed'])->assertOk();
        $last = collect($this->received())->last();
        $this->assertSame(['title' => 'Votre commande', 'body' => "Votre commande #{$orderId} est confirmée par la pharmacie.", 'url' => "/commandes/{$orderId}", 'tag' => "order_status-{$orderId}"], $last);
    }

    public function test_appareil_expire_supprime_et_url_externe_refusee(): void
    {
        Http::fake(['*' => Http::response('', 410)]);
        $client = $this->client();
        $this->subscribe($client);
        WebPush::toUser($client, ['title' => 'x', 'body' => 'y', 'url' => 'https://pirate.example/']);
        $this->assertSame(0, PushSubscription::count());
        $this->assertSame('/notifications', $this->received()[0]['url']);
        $this->assertSame('/notifications', WebPush::safeUrl('//pirate.example'));
        $this->assertSame('/commandes/3', WebPush::safeUrl('/commandes/3'));
    }

    public function test_sans_cles_vapid_rien_n_est_envoye(): void
    {
        Http::fake();
        $client = $this->client();
        $this->subscribe($client);
        config(['services.webpush.private_key' => null]);
        WebPush::toUser($client, ['title' => 'x', 'body' => 'y']);
        Http::assertNothingSent();
    }
}
