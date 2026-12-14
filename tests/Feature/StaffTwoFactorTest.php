<?php

namespace Tests\Feature;

use App\Mail\StaffPasswordResetMail;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use App\Services\Settings;
use App\Support\Totp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\PharmaTestCase;

/** Double authentification et « mot de passe oublié » du back-office. */
class StaffTwoFactorTest extends PharmaTestCase
{
    private function admin(string $role = 'admin_general'): StaffUser
    {
        return StaffUser::create(['name' => 'Agent', 'email' => 'agent' . uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
    }

    private function login(StaffUser $u, string $password = 'MotDePasse123')
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/backoffice/login', ['email' => $u->email, 'password' => $password], $this->backofficeHeaders());
    }

    /** Code valable dans le pas de temps suivant (jamais déjà utilisé). */
    private function code(string $secret, int $offset = 0): string
    {
        return Totp::code(str_replace(' ', '', $secret), Totp::timestep() + $offset);
    }

    /** Active la double authentification et renvoie [clé, codes de secours, en-têtes]. */
    private function enable(StaffUser $u): array
    {
        $h = $this->backofficeHeaders($this->login($u)->assertOk()->json('token'));
        $this->postJson('/api/backoffice/me/two-factor/setup', ['password' => 'mauvais1'], $h)->assertUnprocessable()->assertJsonValidationErrors('password');
        $setup = $this->postJson('/api/backoffice/me/two-factor/setup', ['password' => 'MotDePasse123'], $h)->assertOk();
        $secret = $setup->json('secret');
        $this->assertStringStartsWith('otpauth://totp/PharmaConnect%3A', $setup->json('uri'));

        $this->postJson('/api/backoffice/me/two-factor/confirm', ['code' => '000000'], $h)->assertUnprocessable();
        $codes = $this->postJson('/api/backoffice/me/two-factor/confirm', ['code' => $this->code($secret)], $h)->assertOk()
            ->assertJsonPath('user.two_factor', true)->json('recovery_codes');
        $this->assertCount(8, $codes);

        return [$secret, $codes, $h];
    }

    public function test_totp_matches_rfc_6238(): void
    {
        $seed = Totp::base32Encode('12345678901234567890');
        $this->assertSame('287082', Totp::code($seed, Totp::timestep(59)));
        $this->assertSame('081804', Totp::code($seed, Totp::timestep(1111111109)));
        $this->assertSame(59 / 30 | 0, Totp::verify($seed, '287082', 59));
        $this->assertNull(Totp::verify($seed, '287082', 59 + 120));
        $this->assertNull(Totp::verify($seed, 'abcdef', 59));
        $this->assertSame('12345678901234567890', Totp::base32Decode($seed));
    }

    public function test_login_requires_code_once_enabled_and_secrets_never_leak(): void
    {
        $u = $this->admin();
        [$secret, $codes] = $this->enable($u);

        $raw = DB::connection('backoffice')->table('staff_users')->find($u->id);
        $this->assertStringNotContainsString(str_replace(' ', '', $secret), (string) $raw->two_factor_secret);
        foreach ($codes as $c) {
            $this->assertStringNotContainsString($c, (string) $raw->two_factor_recovery_codes);
        }

        // Mot de passe seul : pas de jeton, seulement un défi.
        $step1 = $this->login($u)->assertOk()->assertJsonPath('two_factor', true)->assertJsonMissingPath('token');
        $challenge = $step1->json('challenge');
        $this->assertSame(64, strlen($challenge));
        $this->getJson('/api/backoffice/me', $this->backofficeHeaders($challenge))->assertUnauthorized();

        $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $challenge, 'code' => '123456'], $this->backofficeHeaders())->assertUnprocessable();
        $token = $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $challenge, 'code' => $this->code($secret, 1)], $this->backofficeHeaders())->assertOk()->json('token');
        $this->getJson('/api/backoffice/me', $this->backofficeHeaders($token))->assertOk()->assertJsonPath('user.two_factor', true)
            ->assertJsonMissingPath('user.two_factor_secret');

        // Un défi ne sert qu'une fois ; un code déjà utilisé est refusé.
        $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $challenge, 'code' => $this->code($secret, 1)], $this->backofficeHeaders())->assertUnprocessable()->assertJsonPath('expired', true);
        $again = $this->login($u)->json('challenge');
        $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $again, 'code' => $this->code($secret, 1)], $this->backofficeHeaders())->assertUnprocessable();

        // Code de secours : accepté une seule fois.
        $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $again, 'code' => strtoupper($codes[0])], $this->backofficeHeaders())->assertOk()->assertJsonStructure(['token']);
        $third = $this->login($u)->json('challenge');
        $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $third, 'code' => $codes[0]], $this->backofficeHeaders())->assertUnprocessable();
    }

    public function test_challenge_dies_after_five_wrong_codes(): void
    {
        $u = $this->admin();
        [$secret] = $this->enable($u);
        $challenge = $this->login($u)->json('challenge');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $challenge, 'code' => '000000'], $this->backofficeHeaders())->assertUnprocessable();
        }
        $this->postJson('/api/backoffice/login/two-factor', ['challenge' => $challenge, 'code' => $this->code($secret, 1)], $this->backofficeHeaders())
            ->assertUnprocessable()->assertJsonPath('expired', true);
    }

    public function test_disable_needs_password_and_code_and_admin_can_reset(): void
    {
        $u = $this->admin();
        [$secret, , $h] = $this->enable($u);
        // La confirmation a fermé les autres sessions mais garde celle-ci.
        $this->getJson('/api/backoffice/me/two-factor', $h)->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('recovery_codes_left', 8);

        $this->deleteJson('/api/backoffice/me/two-factor', ['password' => 'MotDePasse123', 'code' => '000000'], $h)->assertUnprocessable();
        $this->deleteJson('/api/backoffice/me/two-factor', ['password' => 'MotDePasse123', 'code' => $this->code($secret, 1)], $h)->assertOk();
        $this->login($u)->assertOk()->assertJsonStructure(['token']);

        // Téléphone perdu : un super administrateur réinitialise, avec motif ; les sessions sont fermées.
        $this->enable($u);
        $boss = $this->admin('super_admin');
        $bh = $this->backofficeHeaders($this->login($boss)->json('token'));
        $this->postJson("/api/backoffice/administrators/{$u->id}/two-factor/reset", [], $bh)->assertUnprocessable();
        $this->postJson("/api/backoffice/administrators/{$u->id}/two-factor/reset", ['reason' => 'Téléphone perdu'], $bh)->assertOk()->assertJsonPath('admin.two_factor', false);
        $this->assertSame(0, $u->tokens()->count());
        $this->assertDatabaseHas('staff_audit_logs', ['action' => 'admin.two_factor_reset', 'target_id' => $u->id, 'reason' => 'Téléphone perdu'], 'backoffice');
    }

    public function test_mandatory_setting_blocks_platform_until_configured(): void
    {
        \App\Support\AppContext::use(\App\Support\AppContext::PHARMA);
        Settings::put(['backoffice_two_factor_required' => true]);
        $u = $this->admin();
        $h = $this->backofficeHeaders($this->login($u)->assertOk()->json('token'));

        $this->getJson('/api/backoffice/me', $h)->assertOk()->assertJsonPath('user.two_factor_setup_required', true);
        $this->getJson('/api/backoffice/pharmacies', $h)->assertForbidden()->assertJsonPath('code', 'two_factor_setup_required');

        $secret = $this->postJson('/api/backoffice/me/two-factor/setup', ['password' => 'MotDePasse123'], $h)->assertOk()->json('secret');
        $this->postJson('/api/backoffice/me/two-factor/confirm', ['code' => $this->code($secret)], $h)->assertOk();
        $this->getJson('/api/backoffice/pharmacies', $h)->assertOk();
        // Obligatoire : impossible de la retirer soi-même.
        $this->deleteJson('/api/backoffice/me/two-factor', ['password' => 'MotDePasse123', 'code' => $this->code($secret, 1)], $h)->assertUnprocessable();
    }

    public function test_forgot_password_by_email(): void
    {
        Mail::fake();
        Cache::flush();
        $u = $this->admin();
        $h = $this->backofficeHeaders();

        // Même réponse pour une adresse inconnue ; aucun e-mail.
        $unknown = $this->postJson('/api/backoffice/forgot-password', ['email' => 'personne@pc.test'], $h)->assertOk()->json('message');
        $this->assertSame($unknown, $this->postJson('/api/backoffice/forgot-password', ['email' => strtoupper($u->email)], $h)->assertOk()->json('message'));
        $token = null;
        Mail::assertSent(StaffPasswordResetMail::class, function ($m) use ($u, &$token) {
            parse_str(parse_url($m->url, PHP_URL_QUERY), $q);
            $token = $q['token'];

            return $m->hasTo($u->email) && str_starts_with($m->url, rtrim(config('backoffice.frontend_url'), '/') . '/admin/mot-de-passe/nouveau?');
        });
        Mail::assertSentCount(1);
        $this->assertNotSame($token, DB::connection('backoffice')->table('staff_password_resets')->value('token'), 'jeton haché en base');

        // Une session ouverte sera fermée par le changement.
        $old = $this->login($u)->json('token');
        $this->postJson('/api/backoffice/reset-password', ['email' => $u->email, 'token' => str_repeat('x', 64), 'password' => 'NouveauMdp2026', 'password_confirmation' => 'NouveauMdp2026'], $h)->assertUnprocessable();
        $this->postJson('/api/backoffice/reset-password', ['email' => $u->email, 'token' => $token, 'password' => 'court1', 'password_confirmation' => 'court1'], $h)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/backoffice/reset-password', ['email' => $u->email, 'token' => $token, 'password' => 'NouveauMdp2026', 'password_confirmation' => 'NouveauMdp2026'], $h)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/backoffice/me', $this->backofficeHeaders($old))->assertUnauthorized();
        $this->login($u)->assertUnprocessable();
        $this->login($u, 'NouveauMdp2026')->assertOk();
        // Lien à usage unique.
        $this->postJson('/api/backoffice/reset-password', ['email' => $u->email, 'token' => $token, 'password' => 'EncoreUn2026', 'password_confirmation' => 'EncoreUn2026'], $h)->assertUnprocessable();

        // Compte désactivé : pas d'e-mail.
        $u->forceFill(['active' => false])->save();
        DB::connection('backoffice')->table('staff_password_resets')->delete();
        $this->postJson('/api/backoffice/forgot-password', ['email' => $u->email], $h)->assertOk();
        Mail::assertSentCount(1);
    }
}
