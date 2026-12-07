<?php

namespace Tests\Feature;

use App\Mail\OrderPlacedMail;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Notifications\ProductPurchasedNotification;
use App\Services\GmailTokenStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\CreatesShopData;
use Tests\TestCase;

/**
 * Tests de sécurité : contrôle d'accès (IDOR, rôles),
 * tokens, connexion Google, fuites de données, injections.
 */
class SecurityTest extends TestCase
{
    use RefreshDatabase, CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    /*
    |--------------------------------------------------------------------------
    | Authentification et tokens
    |--------------------------------------------------------------------------
    */

    public function test_les_routes_protegees_exigent_un_token(): void
    {
        foreach (['/api/user', '/api/orders', '/api/cart', '/api/conversations', '/api/admin/dashboard', '/api/clients'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_on_ne_peut_pas_s_inscrire_comme_admin(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Pirate',
            'email' => 'pirate@example.com',
            'password' => 'motdepasse123',
            'role' => 'admin',
        ])->assertStatus(422)->assertJsonValidationErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'pirate@example.com']);
    }

    public function test_la_connexion_est_limitee_contre_le_brute_force(): void
    {
        $user = $this->client(['password' => Hash::make('bon-mot-de-passe')]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'mauvais',
            ])->assertStatus(422);
        }

        // 6e essai dans la minute : bloqué, même avec le bon mot de passe.
        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'bon-mot-de-passe',
        ])->assertStatus(429);
    }

    public function test_un_token_expire_apres_7_jours(): void
    {
        $user = $this->client();
        $token = $user->createToken('api-token')->plainTextToken;

        $this->withToken($token)->getJson('/api/user')->assertOk();

        $this->travel(8)->days();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_la_deconnexion_revoque_le_token(): void
    {
        $user = $this->client();
        $token = $user->createToken('api-token')->plainTextToken;

        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_les_champs_sensibles_ne_sont_jamais_renvoyes(): void
    {
        $user = $this->client(['google_id' => '1234567890']);

        $json = $this->actingAs($user, 'sanctum')
            ->getJson('/api/user')
            ->assertOk()
            ->json('user');

        $this->assertArrayNotHasKey('password', $json);
        $this->assertArrayNotHasKey('remember_token', $json);
        $this->assertArrayNotHasKey('google_id', $json);
    }

    /*
    |--------------------------------------------------------------------------
    | Connexion Google
    |--------------------------------------------------------------------------
    */

    private function fakeGoogleUser(string $id, string $email, bool $verified): void
    {
        $googleUser = (new SocialiteUser())
            ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified])
            ->map(['id' => $id, 'email' => $email, 'name' => 'Utilisateur Google']);

        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_google_refuse_un_email_non_verifie(): void
    {
        $victim = $this->client(['email' => 'victime@example.com']);
        $this->fakeGoogleUser('111', 'victime@example.com', false);

        $this->get('/api/auth/google/callback?code=x')
            ->assertRedirectContains('error=');

        $this->assertNull($victim->fresh()->google_id);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_google_coupe_l_acces_d_un_compte_cree_avec_l_email_d_autrui(): void
    {
        // Un pirate a créé un compte avec l'email de la victime (non vérifié).
        $squatted = $this->client([
            'email' => 'victime@example.com',
            'email_verified_at' => null,
            'password' => Hash::make('mot-de-passe-du-pirate'),
        ]);
        $squatted->createToken('token-du-pirate');

        // La vraie propriétaire se connecte avec Google.
        $this->fakeGoogleUser('222', 'victime@example.com', true);

        $this->get('/api/auth/google/callback?code=x')
            ->assertRedirectContains('#token=');

        $squatted->refresh();
        $this->assertSame('222', $squatted->google_id);
        $this->assertNotNull($squatted->email_verified_at);
        $this->assertFalse(Hash::check('mot-de-passe-du-pirate', $squatted->password));
        $this->assertSame(1, $squatted->tokens()->count()); // seul le nouveau token
    }

    public function test_google_refuse_un_autre_compte_google_sur_le_meme_email(): void
    {
        $user = $this->client([
            'email' => 'moi@example.com',
            'google_id' => 'compte-original',
        ]);
        $this->fakeGoogleUser('autre-compte', 'moi@example.com', true);

        $this->get('/api/auth/google/callback?code=x')
            ->assertRedirectContains('error=');

        $this->assertSame('compte-original', $user->fresh()->google_id);
    }

    /*
    |--------------------------------------------------------------------------
    | Gmail expéditeur (OAuth admin)
    |--------------------------------------------------------------------------
    */

    public function test_seul_un_admin_peut_connecter_le_gmail_expediteur(): void
    {
        foreach ([$this->client(), $this->seller()] as $user) {
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/gmail')->assertForbidden();
            $this->actingAs($user, 'sanctum')->getJson('/api/admin/gmail/connect')->assertForbidden();
        }
    }

    public function test_le_retour_gmail_refuse_un_state_falsifie_ou_d_un_non_admin(): void
    {
        Storage::fake('local');
        $seller = $this->seller();

        $states = [
            'pas-chiffre',
            // state valide mais émis pour un vendeur
            Crypt::encryptString(json_encode([
                'purpose' => 'gmail-sender',
                'uid' => $seller->id,
                'exp' => now()->addMinutes(10)->timestamp,
            ])),
            // state d'admin expiré
            Crypt::encryptString(json_encode([
                'purpose' => 'gmail-sender',
                'uid' => $this->admin()->id,
                'exp' => now()->subMinute()->timestamp,
            ])),
        ];

        foreach ($states as $state) {
            $this->get('/api/auth/google/callback?code=x&state=' . urlencode($state))
                ->assertRedirectContains('gmail=error');
        }

        $this->assertNull(app(GmailTokenStore::class)->get());
    }

    /*
    |--------------------------------------------------------------------------
    | Rôles
    |--------------------------------------------------------------------------
    */

    public function test_le_dashboard_admin_est_reserve_aux_admins(): void
    {
        $this->actingAs($this->seller(), 'sanctum')->getJson('/api/admin/dashboard')->assertForbidden();
        $this->actingAs($this->client(), 'sanctum')->getJson('/api/admin/dashboard')->assertForbidden();
        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/dashboard')->assertOk();
    }

    public function test_un_client_ne_peut_pas_creer_de_produit(): void
    {
        $this->actingAs($this->client(), 'sanctum')
            ->postJson('/api/products', ['name' => 'X', 'price' => 1, 'stock' => 1])
            ->assertForbidden();

        $this->assertDatabaseCount('products', 0);
    }

    public function test_un_vendeur_ne_peut_pas_toucher_aux_produits_d_un_autre(): void
    {
        $attacker = $this->seller();
        $product = $this->productOf($this->seller(), ['price' => 500000]);

        $this->actingAs($attacker, 'sanctum')
            ->putJson("/api/products/{$product->id}", ['price' => 1])
            ->assertForbidden();

        $this->actingAs($attacker, 'sanctum')
            ->deleteJson("/api/products/{$product->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'price' => 500000]);
    }

    /*
    |--------------------------------------------------------------------------
    | Commandes
    |--------------------------------------------------------------------------
    */

    public function test_un_client_ne_voit_pas_la_commande_d_un_autre(): void
    {
        $orderId = $this->orderAs($this->client(), [[$this->productOf($this->seller()), 1]]);

        $this->actingAs($this->client(), 'sanctum')
            ->getJson("/api/orders/{$orderId}")
            ->assertForbidden();
    }

    public function test_un_vendeur_ne_voit_que_ses_articles_dans_une_commande_partagee(): void
    {
        $sellerA = $this->seller();
        $sellerB = $this->seller();
        $productA = $this->productOf($sellerA, ['name' => 'Produit A']);
        $productB = $this->productOf($sellerB, ['name' => 'Produit B']);

        $orderId = $this->orderAs($this->client(), [[$productA, 1], [$productB, 1]]);

        $items = $this->actingAs($sellerA, 'sanctum')
            ->getJson("/api/orders/{$orderId}")
            ->assertOk()
            ->json('items');

        $this->assertCount(1, $items);
        $this->assertSame($productA->id, $items[0]['product_id']);

        $listed = $this->actingAs($sellerA, 'sanctum')
            ->getJson('/api/orders')
            ->assertOk()
            ->json('0.items');

        $this->assertCount(1, $listed);
    }

    public function test_un_vendeur_ne_voit_pas_une_commande_sans_ses_produits(): void
    {
        $orderId = $this->orderAs($this->client(), [[$this->productOf($this->seller()), 1]]);

        $this->actingAs($this->seller(), 'sanctum')
            ->getJson("/api/orders/{$orderId}")
            ->assertForbidden();

        $this->actingAs($this->seller(), 'sanctum')
            ->patchJson("/api/orders/{$orderId}/status", ['status' => 'cancelled'])
            ->assertForbidden();
    }

    public function test_un_client_ne_peut_pas_changer_le_statut(): void
    {
        $client = $this->client();
        $orderId = $this->orderAs($client, [[$this->productOf($this->seller()), 1]]);

        $this->actingAs($client, 'sanctum')
            ->patchJson("/api/orders/{$orderId}/status", ['status' => 'delivered'])
            ->assertForbidden();

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'pending']);
    }

    /*
    |--------------------------------------------------------------------------
    | Panier et notifications
    |--------------------------------------------------------------------------
    */

    public function test_on_ne_peut_pas_modifier_le_panier_d_un_autre(): void
    {
        $owner = $this->client();
        $product = $this->productOf($this->seller());

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/cart', ['product_id' => $product->id, 'quantity' => 1])
            ->assertCreated();

        $item = CartItem::firstOrFail();
        $attacker = $this->client();

        $this->actingAs($attacker, 'sanctum')
            ->patchJson("/api/cart/items/{$item->id}", ['quantity' => 99])
            ->assertForbidden();

        $this->actingAs($attacker, 'sanctum')
            ->deleteJson("/api/cart/items/{$item->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('cart_items', ['id' => $item->id, 'quantity' => 1]);
    }

    public function test_on_ne_peut_pas_lire_ou_supprimer_la_notification_d_un_autre(): void
    {
        $owner = $this->client();
        $owner->notify(new ProductPurchasedNotification(1, 'Produit', 1, 'Client'));
        $id = $owner->notifications()->first()->id;

        $attacker = $this->client();

        $this->actingAs($attacker, 'sanctum')->patchJson("/api/notifications/{$id}/read")->assertNotFound();
        $this->actingAs($attacker, 'sanctum')->deleteJson("/api/notifications/{$id}")->assertNotFound();

        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
    }

    /*
    |--------------------------------------------------------------------------
    | Messagerie
    |--------------------------------------------------------------------------
    */

    private function conversationBetween(User $a, User $b): int
    {
        return $this->actingAs($a, 'sanctum')
            ->postJson('/api/conversations', ['participant_id' => $b->id])
            ->assertSuccessful()
            ->json('conversation.id') ?? Conversation::latest('id')->value('id');
    }

    public function test_un_intrus_ne_peut_pas_lire_ni_ecrire_dans_une_conversation(): void
    {
        $conversationId = $this->conversationBetween($this->client(), $this->seller());
        $intruder = $this->client();

        $this->actingAs($intruder, 'sanctum')->getJson("/api/conversations/{$conversationId}")->assertForbidden();
        $this->actingAs($intruder, 'sanctum')->getJson("/api/conversations/{$conversationId}/messages")->assertForbidden();
        $this->actingAs($intruder, 'sanctum')
            ->postJson("/api/conversations/{$conversationId}/messages", ['message' => 'coucou'])
            ->assertForbidden();

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_deux_clients_ne_peuvent_pas_ouvrir_de_conversation(): void
    {
        $this->actingAs($this->client(), 'sanctum')
            ->postJson('/api/conversations', ['participant_id' => $this->client()->id])
            ->assertForbidden();
    }

    public function test_on_ne_peut_pas_supprimer_le_message_d_un_autre(): void
    {
        $client = $this->client();
        $seller = $this->seller();
        $conversationId = $this->conversationBetween($client, $seller);

        $this->actingAs($seller, 'sanctum')
            ->postJson("/api/conversations/{$conversationId}/messages", ['message' => 'Bonjour'])
            ->assertSuccessful();

        $message = Message::firstOrFail();

        $this->actingAs($client, 'sanctum')
            ->deleteJson("/api/messages/{$message->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('messages', ['id' => $message->id]);
    }

    public function test_un_intrus_ne_peut_pas_s_abonner_au_canal_d_une_conversation(): void
    {
        $client = $this->client();
        $conversationId = $this->conversationBetween($client, $this->seller());

        $channels = Broadcast::driver()->getChannels();
        $conversationChannel = $channels['conversation.{conversationId}'];
        $userChannel = $channels['App.Models.User.{id}'];

        $this->assertTrue($conversationChannel($client, $conversationId));
        $this->assertFalse($conversationChannel($this->client(), $conversationId));

        $this->assertTrue($userChannel($client, $client->id));
        $this->assertFalse($userChannel($client, $client->id + 1));
    }

    /*
    |--------------------------------------------------------------------------
    | Fuites de données
    |--------------------------------------------------------------------------
    */

    public function test_un_vendeur_ne_voit_que_ses_propres_clients(): void
    {
        $seller = $this->seller();
        $buyer = $this->client(['email' => 'acheteur@example.com']);
        $contact = $this->client(['email' => 'contact@example.com']);
        $stranger = $this->client(['email' => 'inconnu@example.com']);

        $this->orderAs($buyer, [[$this->productOf($seller), 1]]);
        $this->conversationBetween($contact, $seller);

        $emails = collect(
            $this->actingAs($seller, 'sanctum')->getJson('/api/clients')->assertOk()->json()
        )->pluck('email');

        $this->assertEqualsCanonicalizing(
            ['acheteur@example.com', 'contact@example.com'],
            $emails->all()
        );

        // L'admin voit tout le monde.
        $this->assertContains(
            'inconnu@example.com',
            collect($this->actingAs($this->admin(), 'sanctum')->getJson('/api/clients')->json())->pluck('email')
        );

        $this->actingAs($stranger, 'sanctum')->getJson('/api/clients')->assertForbidden();
    }

    public function test_un_produit_public_n_expose_pas_les_donnees_privees_du_vendeur(): void
    {
        $seller = $this->seller(['google_id' => '999']);
        $seller->forceFill(['last_seen_at' => now()])->save();
        $product = $this->productOf($seller);

        $owner = $this->getJson("/api/products/{$product->id}")->assertOk()->json('user');

        $this->assertSame(
            // profile_photo_url : simple URL publique dérivée de profile_photo.
            ['id', 'name', 'email', 'role', 'profile_photo', 'profile_photo_url'],
            array_keys($owner)
        );
    }

    public function test_une_erreur_serveur_ne_renvoie_pas_de_details_techniques(): void
    {
        $product = $this->productOf($this->seller());

        // Provoque une erreur interne au milieu de la commande.
        Order::creating(function () {
            throw new \RuntimeException('SQLSTATE[42S02] détail interne secret');
        });

        $this->actingAs($this->client(), 'sanctum')
            ->postJson('/api/orders', [
                'order_type' => 'purchase',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertStatus(500)
            ->assertJsonMissingPath('error')
            ->assertDontSee('SQLSTATE');
    }

    /*
    |--------------------------------------------------------------------------
    | Injection dans les e-mails
    |--------------------------------------------------------------------------
    */

    public function test_un_nom_piege_ne_cree_pas_de_lien_dans_l_email(): void
    {
        $trap = '[Compte suspendu, cliquez ici](https://site-pirate.example)';

        $seller = $this->seller();
        $client = $this->client(['name' => $trap]);
        $product = $this->productOf($seller, ['name' => $trap]);

        $order = Order::find($this->orderAs($client, [[$product, 1]]));

        foreach (['client' => $client, 'vendeur' => $seller, 'admin' => $this->admin()] as $audience => $recipient) {
            $html = (new OrderPlacedMail($order, $recipient, $audience))->render();

            $this->assertStringNotContainsString('href="https://site-pirate.example"', $html);
            $this->assertStringContainsString('Compte suspendu, cliquez ici', $html);
        }
    }
}
