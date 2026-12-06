<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Models\User;
use App\Services\GmailTokenStore;
use App\Support\AppContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\PharmaTestCase;

/**
 * Même backend, deux bases : ShopX (connexion mysql) et PharmaConnect (connexion pharma),
 * choisie par l'en-tête X-App. Vérifie qu'aucune donnée ni aucun accès ne passe d'un site à l'autre.
 */
class AppContextTest extends PharmaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config([
            'services.frontend.url' => 'http://shopx.test',
            'pharma.frontend_url' => 'http://pharma.test',
            'services.google.client_id' => 'client-id',
            'services.google.client_secret' => 'secret',
            'services.google.redirect' => 'http://api.test/api/auth/google/callback',
        ]);
    }

    private function register(array $headers, string $email): \Illuminate\Testing\TestResponse
    {
        // En-têtes passés à CETTE requête seulement (withHeaders() les garderait pour les suivantes).
        return $this->postJson('/api/register', [
            'name' => 'Test',
            'email' => $email,
            'password' => 'motdepasse123',
        ], $headers);
    }

    private function usersIn(string $connection, string $email): int
    {
        return DB::connection($connection)->table('users')->where('email', $email)->count();
    }

    public function test_sans_en_tete_le_backend_utilise_la_base_shopx(): void
    {
        $this->register([], 'shopx@example.com')->assertCreated();

        $this->assertSame(1, $this->usersIn('mysql', 'shopx@example.com'));
        $this->assertSame(0, $this->usersIn('pharma', 'shopx@example.com'));
    }

    public function test_l_en_tete_x_app_bascule_sur_la_base_pharmaconnect(): void
    {
        $this->register($this->pharmaHeaders(), 'pharma@example.com')->assertCreated();

        $this->assertSame(1, $this->usersIn('pharma', 'pharma@example.com'));
        $this->assertSame(0, $this->usersIn('mysql', 'pharma@example.com'));
    }

    public function test_une_valeur_inconnue_de_x_app_reste_sur_shopx(): void
    {
        $this->register(['X-App' => 'autre-chose'], 'inconnu@example.com')->assertCreated();

        $this->assertSame(1, $this->usersIn('mysql', 'inconnu@example.com'));
        $this->assertSame(0, $this->usersIn('pharma', 'inconnu@example.com'));
    }

    public function test_un_meme_email_peut_avoir_un_compte_independant_sur_chaque_site(): void
    {
        $this->register([], 'double@example.com')->assertCreated();
        $this->register($this->pharmaHeaders(), 'double@example.com')->assertCreated();

        $this->assertSame(1, $this->usersIn('mysql', 'double@example.com'));
        $this->assertSame(1, $this->usersIn('pharma', 'double@example.com'));
    }

    public function test_un_token_pharmaconnect_est_refuse_par_shopx_et_inversement(): void
    {
        $pharmaToken = $this->register($this->pharmaHeaders(), 'p@example.com')->json('token');
        $shopxToken = $this->register([], 's@example.com')->json('token');

        $user = function (string $token, bool $pharma) {
            // Comme un nouveau processus PHP : aucun utilisateur gardé d'une requête précédente.
            $this->app['auth']->forgetGuards();

            return $this->getJson('/api/user', $pharma ? $this->pharmaHeaders($token) : ['Authorization' => "Bearer {$token}"]);
        };

        $user($pharmaToken, true)->assertOk()->assertJsonPath('user.email', 'p@example.com');
        $user($pharmaToken, false)->assertUnauthorized();
        $user($shopxToken, false)->assertOk()->assertJsonPath('user.email', 's@example.com');
        $user($shopxToken, true)->assertUnauthorized();
    }

    public function test_une_requete_shopx_apres_une_requete_pharmaconnect_revient_sur_la_base_shopx(): void
    {
        // Même processus pour plusieurs requêtes (comme les tests, Octane ou une file d'attente).
        $this->register($this->pharmaHeaders(), 'avant@example.com')->assertCreated();
        $this->register([], 'apres@example.com')->assertCreated();

        $this->assertSame(1, $this->usersIn('mysql', 'apres@example.com'));
        $this->assertSame(0, $this->usersIn('pharma', 'apres@example.com'));
        $this->assertSame('http://shopx.test', config('services.frontend.url'));
    }

    public function test_le_lien_google_de_pharmaconnect_porte_le_site_dans_le_state(): void
    {
        $pharma = $this->get('/api/auth/google?app=pharmaconnect')->assertRedirect()->headers->get('Location');
        $shopx = $this->get('/api/auth/google')->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('state=pharmaconnect%3Alogin', $pharma);
        $this->assertStringNotContainsString('state=', $shopx);
    }

    public function test_le_retour_google_revient_sur_le_bon_site(): void
    {
        $this->get('/api/auth/google/callback?error=access_denied&state=pharmaconnect%3Alogin')
            ->assertRedirect()
            ->assertRedirectContains('http://pharma.test/auth/google/callback?error=');

        $this->get('/api/auth/google/callback?error=access_denied')
            ->assertRedirectContains('http://shopx.test/auth/google/callback?error=');
    }

    public function test_la_connexion_google_pharmaconnect_cree_le_compte_dans_sa_base(): void
    {
        $googleUser = (new SocialiteUser())
            ->setRaw(['sub' => 'g-1', 'email' => 'google@example.com', 'email_verified' => true])
            ->map(['id' => 'g-1', 'email' => 'google@example.com', 'name' => 'Google']);
        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get('/api/auth/google/callback?code=abc&state=pharmaconnect%3Alogin')
            ->assertRedirectContains('http://pharma.test/auth/google/callback#token=');

        $this->assertSame(1, $this->usersIn('pharma', 'google@example.com'));
        $this->assertSame(0, $this->usersIn('mysql', 'google@example.com'));
    }

    public function test_un_state_gmail_shopx_rejoue_comme_pharmaconnect_est_refuse(): void
    {
        // Un admin existe avec le même id dans les deux bases.
        $shopxAdmin = User::factory()->create(['role' => 'admin']);
        AppContext::use(AppContext::PHARMA);
        User::factory()->create(['id' => $shopxAdmin->id, 'role' => 'admin', 'email' => 'admin-pharma@example.com']);
        AppContext::use(AppContext::SHOPX);

        // State émis par ShopX (app = shopx), rejoué avec le préfixe PharmaConnect.
        $state = Crypt::encryptString(json_encode([
            'purpose' => 'gmail-sender',
            'uid' => $shopxAdmin->id,
            'app' => AppContext::SHOPX,
            'exp' => now()->addMinutes(10)->timestamp,
        ]));

        $store = Mockery::mock(GmailTokenStore::class);
        $store->shouldNotReceive('save');
        $this->app->instance(GmailTokenStore::class, $store);

        $this->get('/api/auth/google/callback?code=abc&state=' . urlencode('pharmaconnect:' . $state))
            ->assertRedirectContains('gmail=error');
    }

    public function test_le_pixel_des_mails_pharmaconnect_vise_la_base_pharmaconnect(): void
    {
        AppContext::use(AppContext::PHARMA);
        $user = User::factory()->create();
        $log = EmailLog::create(['user_id' => $user->id, 'email' => $user->email, 'audience' => 'client', 'status' => EmailLog::SENT]);
        $url = $log->trackingUrl();
        AppContext::use(AppContext::SHOPX);

        $this->assertStringContainsString('app=pharmaconnect', $url);

        $this->get($url)->assertOk();

        $this->assertNotNull(DB::connection('pharma')->table('email_logs')->where('id', $log->id)->value('opened_at'));
    }
}
