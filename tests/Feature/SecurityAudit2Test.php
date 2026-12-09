<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Setting;
use App\Models\SupportTicket;
use App\Services\Settings;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Audit de sécurité du 10/12/2026 (modules Abonnements, Support, Notifications, Contenus,
 * Rapports, Paramètres, espace officine) : chaque test verrouille une protection.
 */
class SecurityAudit2Test extends PharmaTestCase
{
    use CreatesShopData;

    private function login(StaffUser $staff): array
    {
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    private function platform(string $role): StaffUser
    {
        return StaffUser::create(['name' => $role, 'email' => $role . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
    }

    private function officine(string $role, int $shopId, ?StaffUser $staff = null): StaffUser
    {
        $staff ??= StaffUser::create(['name' => $role, 'email' => $role . uniqid() . '@officine.test', 'password' => 'MotDePasse123', 'role_id' => null]);
        StaffPharmacy::create(['staff_user_id' => $staff->id, 'shop_id' => $shopId, 'role_id' => Role::where('slug', $role)->value('id')]);

        return $staff;
    }

    /** Un titulaire (même tout-puissant dans son officine) n'atteint aucun module MUZAYA. */
    public function test_l_officine_n_atteint_aucun_module_muzaya(): void
    {
        AppContext::use(AppContext::PHARMA);
        $h = $this->login($this->officine('titulaire', $this->seller()->shop->id));

        foreach ([
            ['GET', '/settings'], ['PATCH', '/settings'], ['GET', '/support'], ['GET', '/support-feedback'],
            ['GET', '/broadcasts'], ['POST', '/broadcasts'], ['GET', '/contents'], ['POST', '/contents'],
            ['GET', '/reports/orders'], ['GET', '/subscriptions'], ['POST', '/subscriptions'], ['GET', '/subscription-plans'],
        ] as [$method, $path]) {
            $this->json($method, "/api/backoffice{$path}", [], $h)->assertForbidden();
        }
    }

    /** Paramètres : seules les clés connues sont enregistrées ; liens dangereux refusés. */
    public function test_parametres_sans_affectation_de_masse_ni_lien_dangereux(): void
    {
        $h = $this->login($this->platform('technique'));

        $this->patchJson('/api/backoffice/settings', ['platform_name' => 'PharmaConnect', 'app_key' => 'pirate', 'APP_DEBUG' => true, 'role' => 'admin'], $h)->assertOk();
        AppContext::use(AppContext::PHARMA);
        $this->assertSame(['platform_name'], Setting::pluck('key')->all());

        foreach (['javascript:alert(1)', 'data:text/html,<script>', 'http://non-chiffre.cg', '//pirate.cg'] as $url) {
            $this->patchJson('/api/backoffice/settings', ['social_facebook' => $url], $h)->assertUnprocessable();
        }
        $this->patchJson('/api/backoffice/settings', ['support_phone' => '<img src=x onerror=alert(1)>'], $h)->assertUnprocessable();
        $this->patchJson('/api/backoffice/settings', ['backoffice_max_login_attempts' => 1000], $h)->assertUnprocessable(); // pas de désactivation du blocage
        $this->patchJson('/api/backoffice/settings', ['backoffice_session_minutes' => 1], $h)->assertUnprocessable();
    }

    /** Les réglages non publics (sécurité, règles internes) ne sortent jamais sur le site. */
    public function test_seuls_les_reglages_publics_sont_exposes(): void
    {
        $site = $this->getJson('/api/site', $this->pharmaHeaders())->assertOk()->json('settings');
        foreach (Settings::DEFINITIONS as $key => $def) {
            $def[5] ? $this->assertArrayHasKey($key, $site) : $this->assertArrayNotHasKey($key, $site);
        }
    }

    /** Support : un ticket n'est lisible que par son auteur (site) ou sa pharmacie (officine). */
    public function test_support_isolation_des_tickets(): void
    {
        AppContext::use(AppContext::PHARMA);
        $owner = $this->seller();
        $intruder = $this->seller();
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/support/tickets', ['subject' => 'Mot de passe', 'category' => 'compte', 'message' => 'Je n’arrive plus à me connecter.'], $this->pharmaHeaders())->assertCreated()->json('ticket.id');

        $this->app['auth']->forgetGuards();
        $this->actingAs($intruder, 'sanctum')->getJson("/api/support/tickets/{$id}", $this->pharmaHeaders())->assertNotFound();
        $this->actingAs($intruder, 'sanctum')->postJson("/api/support/tickets/{$id}/reply", ['body' => 'intrusion'], $this->pharmaHeaders())->assertNotFound();
        // Une autre officine ne voit pas le ticket (même via son espace).
        $h = $this->login($this->officine('titulaire', $intruder->shop->id));
        $this->getJson("/api/backoffice/officine/{$intruder->shop->id}/support/{$id}", $h)->assertNotFound();
        $this->assertSame(1, SupportTicket::find($id)->messages()->count());
        // Un demandeur ne peut ni ouvrir en « urgente » ni écrire un message vide.
        $this->app['auth']->forgetGuards();
        $this->actingAs($owner, 'sanctum')->postJson('/api/support/tickets', ['subject' => 'Test', 'category' => 'compte', 'priority' => 'urgente', 'message' => 'Message assez long.'], $this->pharmaHeaders())->assertUnprocessable();
        $this->actingAs($owner, 'sanctum')->postJson('/api/support/tickets', ['subject' => 'Test', 'category' => 'inconnue', 'message' => 'Message assez long.'], $this->pharmaHeaders())->assertUnprocessable();
    }

    /** Le support sans « support.manage » lit mais n'écrit pas. */
    public function test_support_lecture_seule_sans_permission_de_gestion(): void
    {
        AppContext::use(AppContext::PHARMA);
        $ticket = SupportTicket::create(['requester_name' => 'X', 'subject' => 'Test', 'category' => 'autre', 'status' => 'open']);
        $role = Role::create(['slug' => 'lecteur_support', 'scope' => 'platform', 'name' => 'Lecteur support']);
        $role->permissions()->sync(\App\Models\Backoffice\Permission::where('slug', 'support.view')->pluck('id'));
        $h = $this->login(StaffUser::create(['name' => 'L', 'email' => 'l' . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => $role->id]));

        $this->getJson("/api/backoffice/support/{$ticket->id}", $h)->assertOk();
        $this->postJson("/api/backoffice/support/{$ticket->id}/reply", ['body' => 'réponse'], $h)->assertForbidden();
        $this->patchJson("/api/backoffice/support/{$ticket->id}", ['status' => 'closed'], $h)->assertForbidden();
    }

    /** Un compte MUZAYA rattaché à une officine reste hors de portée du titulaire. */
    public function test_le_titulaire_ne_reprend_pas_la_main_sur_un_compte_muzaya(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $super = $this->platform('super_admin');
        $h = $this->login($this->officine('titulaire', $shop->id));

        // Rattacher l'e-mail d'un super administrateur : le compte existant est rattaché, son mot de passe ne change pas…
        $memberId = $this->postJson("/api/backoffice/officine/{$shop->id}/team", ['name' => 'X', 'email' => $super->email, 'role_id' => Role::where('slug', 'caissier')->value('id'), 'password' => 'Piratage12345'], $h)->assertCreated()->json('member.id');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('MotDePasse123', $super->fresh()->password));
        // … et le titulaire ne peut pas le réinitialiser.
        $this->postJson("/api/backoffice/officine/{$shop->id}/team/{$memberId}/password", ['password' => 'Piratage12345', 'reason' => 'test'], $h)->assertForbidden();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('MotDePasse123', $super->fresh()->password));
    }

    /** Contenus : adresses contrôlées, brouillons invisibles, pages inconnues en 404. */
    public function test_contenus_publics_sans_fuite_de_brouillon(): void
    {
        $h = $this->login($this->platform('admin_general'));
        $this->postJson('/api/backoffice/contents', ['type' => 'page', 'title' => 'Brouillon secret', 'slug' => 'secret', 'body' => 'Projet interne'], $h)->assertCreated();
        foreach (['../../etc/passwd', 'a b', 'UPPER', 'é'] as $slug) {
            $this->postJson('/api/backoffice/contents', ['type' => 'page', 'title' => 'X', 'slug' => $slug], $h)->assertUnprocessable();
        }
        $this->getJson('/api/pages/secret', $this->pharmaHeaders())->assertNotFound();
        $this->assertStringNotContainsString('Projet interne', json_encode($this->getJson('/api/site', $this->pharmaHeaders())->json()));
    }

    /** Connexion du site : même réponse pour un e-mail inconnu et un mauvais mot de passe. */
    public function test_pas_d_enumeration_des_comptes_a_la_connexion(): void
    {
        AppContext::use(AppContext::PHARMA);
        $user = $this->client(['password' => 'secret123']);

        $unknown = $this->postJson('/api/login', ['email' => 'inconnu@exemple.cg', 'password' => 'secret123'], $this->pharmaHeaders())->assertUnprocessable()->json();
        $wrong = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'mauvais'], $this->pharmaHeaders())->assertUnprocessable()->json();
        $this->assertSame($unknown, $wrong);
        // Compte suspendu : révélé seulement avec le bon mot de passe.
        $user->forceFill(['suspended_at' => now()])->save();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'mauvais'], $this->pharmaHeaders())->assertUnprocessable()->assertJsonPath('errors.email.0', 'Les identifiants sont incorrects.');
    }

    /** Rapports : période bornée et formats contrôlés (pas de format arbitraire). */
    public function test_rapports_parametres_controles(): void
    {
        $h = $this->login($this->platform('finance'));
        $this->getJson('/api/backoffice/reports/orders?format=php', $h)->assertUnprocessable();
        $this->getJson('/api/backoffice/reports/orders?from=pas-une-date', $h)->assertUnprocessable();
        $this->getJson('/api/backoffice/reports/orders?from=2026-12-10&to=2026-01-01', $h)->assertUnprocessable();
        $this->getJson('/api/backoffice/reports/..%2F..%2Fetc', $h)->assertNotFound();
    }
}
