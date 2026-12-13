<?php

namespace Tests\Feature;

use App\Http\Controllers\Backoffice\PharmacyController;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffUser;
use App\Models\Shop;
use App\Models\User;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * PharmaConnect : les pharmacies ne s'inscrivent plus en ligne, MUZAYA les inscrit
 * depuis le back-office. ShopX garde l'inscription des vendeurs.
 */
class PharmacyEnrollmentTest extends PharmaTestCase
{
    use CreatesShopData;

    private function staff(string $role): array
    {
        $staff = StaffUser::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.cg', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Pharmacie du Plateau',
            'address' => 'Avenue Foch',
            'neighborhood' => 'Plateau',
            'city' => 'Brazzaville',
            'phone' => '06 123 45 67',
            'hours' => 'Lun–Sam, 8h–20h',
            'owner_name' => 'Dr Mabiala',
            'owner_email' => 'Titulaire@Plateau.cg',
        ], $over);
    }

    public function test_le_site_pharmaconnect_refuse_l_inscription_d_une_pharmacie(): void
    {
        $this->postJson('/api/register', ['name' => 'Mini', 'email' => 'mini@a.cg', 'password' => 'motdepasse1', 'role' => 'vendeur'], $this->pharmaHeaders())
            ->assertForbidden()
            ->assertJsonPath('message', 'Les pharmacies sont inscrites par l’équipe PharmaConnect. Contactez-nous pour référencer votre officine.');
        $this->assertSame(0, User::where('email', 'mini@a.cg')->count());

        // Un client peut toujours créer son compte.
        $this->postJson('/api/register', ['name' => 'Client', 'email' => 'client@a.cg', 'password' => 'motdepasse1'], $this->pharmaHeaders())->assertCreated();
    }

    public function test_un_client_ne_peut_pas_ouvrir_de_pharmacie_lui_meme(): void
    {
        $token = $this->postJson('/api/register', ['name' => 'Client', 'email' => 'c2@a.cg', 'password' => 'motdepasse1'], $this->pharmaHeaders())->json('token');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/shop', ['name' => 'Ma pharmacie', 'description' => 'x'], $this->pharmaHeaders($token))->assertForbidden();
        $this->assertSame(0, Shop::count());
    }

    public function test_shopx_garde_l_inscription_des_vendeurs(): void
    {
        $this->postJson('/api/register', ['name' => 'Vendeur', 'email' => 'v@shopx.cg', 'password' => 'motdepasse1', 'role' => 'vendeur'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('user.role', 'vendeur');
    }

    public function test_muzaya_inscrit_une_pharmacie_verifiee_et_son_titulaire(): void
    {
        $h = $this->staff('super_admin');
        $res = $this->postJson('/api/backoffice/pharmacies', $this->payload(), $h)->assertCreated();

        $password = $res->json('credentials.password');
        $this->assertSame('titulaire@plateau.cg', $res->json('credentials.email'));
        $this->assertMatchesRegularExpression('/^(?=.*[a-zA-Z])(?=.*[2-9])[a-zA-HJ-NP-Z2-9]{12}$/', $password);
        $this->assertDoesNotMatchRegularExpression('/[01OlI]/', $password);

        AppContext::use(AppContext::PHARMA);
        $shop = Shop::where('name', 'Pharmacie du Plateau')->firstOrFail();
        $this->assertSame('verified', $shop->verification_status);
        $this->assertNotNull($shop->verified_at);
        $this->assertStringContainsString('Adresse : Avenue Foch, Plateau, Brazzaville', $shop->description);
        $this->assertStringContainsString('Téléphone : 06 123 45 67', $shop->description);
        $this->assertSame('vendeur', $shop->user->role);
        $this->assertSame(1, StaffAuditLog::where('action', 'pharmacy.created')->count());
        // Le mot de passe n'est jamais journalisé.
        $this->assertStringNotContainsString($password, json_encode(StaffAuditLog::where('action', 'pharmacy.created')->first()->toArray()));

        // Le titulaire se connecte sur le site avec les identifiants transmis.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'titulaire@plateau.cg', 'password' => $password], $this->pharmaHeaders())
            ->assertOk()->assertJsonPath('user.role', 'vendeur');

        // La pharmacie apparaît dans la liste publique.
        $this->getJson('/api/shops', $this->memberHeaders())->assertOk()->assertJsonFragment(['name' => 'Pharmacie du Plateau']);
    }

    public function test_mot_de_passe_choisi_doublon_et_validation(): void
    {
        $h = $this->staff('super_admin');
        $this->postJson('/api/backoffice/pharmacies', $this->payload(['password' => 'Plateau2026Pharma']), $h)
            ->assertCreated()->assertJsonPath('credentials.password', 'Plateau2026Pharma');

        // Même e-mail : refusé, et rien n'est créé.
        $this->postJson('/api/backoffice/pharmacies', $this->payload(['name' => 'Autre']), $h)
            ->assertUnprocessable()->assertJsonValidationErrors('owner_email');
        $this->postJson('/api/backoffice/pharmacies', $this->payload(['owner_email' => 'x@y.cg', 'password' => 'court']), $h)
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/backoffice/pharmacies', $this->payload(['owner_email' => 'z@y.cg', 'phone' => '<script>']), $h)
            ->assertUnprocessable()->assertJsonValidationErrors('phone');

        AppContext::use(AppContext::PHARMA);
        $this->assertSame(1, Shop::count());
    }

    public function test_droits_et_isolement_des_jetons(): void
    {
        // Le support ne peut pas inscrire de pharmacie.
        $this->postJson('/api/backoffice/pharmacies', $this->payload(), $this->staff('support'))->assertForbidden();

        // Un jeton du site ne donne pas accès au back-office.
        AppContext::use(AppContext::PHARMA);
        $token = $this->seller()->createToken('t')->plainTextToken;
        AppContext::use(AppContext::SHOPX);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/backoffice/pharmacies', $this->payload(), $this->backofficeHeaders($token))->assertUnauthorized();
    }

    public function test_mot_de_passe_provisoire_aleatoire(): void
    {
        $all = array_map(fn () => PharmacyController::temporaryPassword(), range(1, 50));
        $this->assertCount(50, array_unique($all));
    }

    public function test_le_titulaire_change_son_mot_de_passe_provisoire(): void
    {
        $h = $this->staff('super_admin');
        $temp = $this->postJson('/api/backoffice/pharmacies', $this->payload(), $h)->assertCreated()->json('credentials.password');

        $this->app['auth']->forgetGuards();
        $other = $this->postJson('/api/login', ['email' => 'titulaire@plateau.cg', 'password' => $temp], $this->pharmaHeaders())->json('token');
        $this->app['auth']->forgetGuards();
        $mine = $this->postJson('/api/login', ['email' => 'titulaire@plateau.cg', 'password' => $temp], $this->pharmaHeaders())->json('token');

        $this->app['auth']->forgetGuards();
        $this->putJson('/api/profile/password', ['current_password' => 'faux', 'password' => 'Nouveau2026', 'password_confirmation' => 'Nouveau2026'], $this->pharmaHeaders($mine))
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->putJson('/api/profile/password', ['current_password' => $temp, 'password' => 'court', 'password_confirmation' => 'court'], $this->pharmaHeaders($mine))
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->putJson('/api/profile/password', ['current_password' => $temp, 'password' => 'Nouveau2026', 'password_confirmation' => 'Autre2026'], $this->pharmaHeaders($mine))
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->putJson('/api/profile/password', ['current_password' => $temp, 'password' => 'Nouveau2026', 'password_confirmation' => 'Nouveau2026'], $this->pharmaHeaders($mine))
            ->assertOk();

        // L'autre session est fermée, la session en cours reste ouverte.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/user', $this->pharmaHeaders($other))->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/user', $this->pharmaHeaders($mine))->assertOk();

        // Ancien mot de passe refusé, nouveau accepté.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'titulaire@plateau.cg', 'password' => $temp], $this->pharmaHeaders())->assertStatus(422);
        $this->postJson('/api/login', ['email' => 'titulaire@plateau.cg', 'password' => 'Nouveau2026'], $this->pharmaHeaders())->assertOk();
    }
}
