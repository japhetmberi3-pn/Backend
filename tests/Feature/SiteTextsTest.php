<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffUser;
use App\Services\SiteTexts;
use Tests\PharmaTestCase;

/** Module « Textes du site » : l'équipe modifie les textes affichés sur PharmaConnect. */
class SiteTextsTest extends PharmaTestCase
{
    private function staff(string $role): array
    {
        $staff = StaffUser::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.cg', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    public function test_modifier_retablir_et_publier_les_textes(): void
    {
        $h = $this->staff('super_admin');
        $res = $this->getJson('/api/backoffice/texts', $h)->assertOk();
        $this->assertCount(count(SiteTexts::DEFINITIONS), $res->json('texts'));
        $this->assertSame('Connexion', collect($res->json('texts'))->firstWhere('key', 'login.title')['value']);

        // Le site ne reçoit rien tant que rien n'est modifié.
        $this->assertSame([], $this->getJson('/api/site', $this->pharmaHeaders())->assertOk()->json('texts'));

        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => '  Bienvenue  ', 'menu.orders' => 'Mes achats', 'inconnu' => 'x']], $h)->assertOk();
        $site = $this->getJson('/api/site', $this->pharmaHeaders())->json('texts');
        $this->assertSame(['login.title' => 'Bienvenue', 'menu.orders' => 'Mes achats'], collect($site)->sortKeys()->all());
        $this->assertSame(1, StaffAuditLog::where('action', 'texts.updated')->count());

        // Vide ou identique au texte d'origine : texte d'origine rétabli.
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => '', 'menu.orders' => 'Mes commandes']], $h)->assertOk()
            ->assertJsonPath('texts.' . array_search('login.title', array_keys(SiteTexts::DEFINITIONS)) . '.modified', false);
        $this->assertSame([], $this->getJson('/api/site', $this->pharmaHeaders())->json('texts'));
    }

    public function test_validation_et_droits(): void
    {
        $h = $this->staff('super_admin');
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => str_repeat('a', 61)]], $h)
            ->assertUnprocessable()->assertJsonPath('errors', ['texts.login.title' => ['Texte trop long : 60 caractères au maximum.']]);
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => ['x']]], $h)->assertUnprocessable();
        $this->patchJson('/api/backoffice/texts', ['texts' => ['inconnu' => 'x']], $h)->assertUnprocessable();

        // Un texte avec du HTML est gardé tel quel (le site l'affiche comme du texte, sans l'exécuter).
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => '<script>x</script>']], $h)->assertOk();
        $this->assertSame('<script>x</script>', SiteTexts::get('login.title'));

        $this->getJson('/api/backoffice/texts', $this->staff('support'))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => 'x']], $this->backofficeHeaders())->assertUnauthorized();
    }
}
