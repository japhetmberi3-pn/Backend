<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Models\User;
use App\Support\AppContext;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Mot de passe oublié : lien par e-mail, usage unique, expiration, fermeture des sessions. */
class PasswordResetTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        Mail::fake();
        $this->withoutDefer();
    }

    private function h(): array
    {
        return $this->pharmaHeaders() + ['Accept' => 'application/json'];
    }

    /** Demande un lien et renvoie le jeton reçu par e-mail. */
    private function requestToken(User $u): string
    {
        $this->postJson('/api/auth/forgot-password', ['email' => strtoupper($u->email)], $this->h())->assertOk();
        $token = null;
        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $m) use ($u, &$token) {
            parse_str((string) parse_url($m->url, PHP_URL_QUERY), $q);
            $token = $q['token'] ?? null;

            return $m->hasTo($u->email) && str_starts_with($m->url, config('pharma.frontend_url') . '/mot-de-passe/nouveau?');
        });

        return (string) $token;
    }

    public function test_parcours_complet_et_sessions_fermees(): void
    {
        $u = $this->client();
        $u->createToken('ancien-telephone');
        $token = $this->requestToken($u);
        $this->assertSame(64, strlen($token));
        // Jeton stocké haché, jamais en clair.
        $this->assertNotSame($token, $u->getConnection()->table('password_reset_tokens')->value('token'));

        $this->postJson('/api/auth/reset-password', ['email' => $u->email, 'token' => $token, 'password' => 'Nouveau2026', 'password_confirmation' => 'Nouveau2026'], $this->h())->assertOk();

        $u->refresh();
        $this->assertTrue(Hash::check('Nouveau2026', $u->password));
        $this->assertSame(0, $u->tokens()->count());
        $this->assertSame('security', $u->notifications()->first()->data['type']);

        // Le lien ne sert qu'une fois.
        $this->postJson('/api/auth/reset-password', ['email' => $u->email, 'token' => $token, 'password' => 'Autre2026x', 'password_confirmation' => 'Autre2026x'], $this->h())
            ->assertUnprocessable()->assertJsonValidationErrors('token');

        // Connexion avec le nouveau mot de passe.
        $this->postJson('/api/login', ['email' => $u->email, 'password' => 'Nouveau2026'], $this->h())->assertOk();
    }

    public function test_aucune_fuite_sur_les_adresses_inscrites(): void
    {
        $u = $this->client();
        $known = $this->postJson('/api/auth/forgot-password', ['email' => $u->email], $this->h())->assertOk()->json('message');
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'personne@inconnu.cg'], $this->h())->assertOk()->json('message');
        $this->assertSame($known, $unknown);
        Mail::assertSentCount(1);

        // Pas de deuxième e-mail dans la minute (anti-harcèlement).
        $this->postJson('/api/auth/forgot-password', ['email' => $u->email], $this->h())->assertOk();
        Mail::assertSentCount(1);
    }

    public function test_jeton_faux_expire_ou_mot_de_passe_faible_refuses(): void
    {
        $u = $this->client();
        $token = $this->requestToken($u);
        $ok = ['email' => $u->email, 'token' => $token, 'password' => 'Nouveau2026', 'password_confirmation' => 'Nouveau2026'];

        $this->postJson('/api/auth/reset-password', ['token' => str_repeat('a', 64)] + $ok, $this->h())->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson('/api/auth/reset-password', ['email' => $this->client()->email] + $ok, $this->h())->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson('/api/auth/reset-password', ['password' => 'court', 'password_confirmation' => 'court'] + $ok, $this->h())->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/auth/reset-password', ['password_confirmation' => 'Different1'] + $ok, $this->h())->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->travel(61)->minutes();
        $this->postJson('/api/auth/reset-password', $ok, $this->h())->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertFalse(Hash::check('Nouveau2026', $u->fresh()->password));
    }
}
