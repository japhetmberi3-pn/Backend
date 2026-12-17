<?php

namespace Tests\Feature;

use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmFollowup;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffNotification;
use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** CRM commercial : visibilité, étapes, échanges, relances, inscription et statistiques. */
class CrmTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
    }

    private function member(string $role, string $name = 'Agent'): StaffUser
    {
        return StaffUser::create(['name' => $name, 'email' => $role . uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
    }

    private function login(StaffUser $s): array
    {
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token'));
    }

    private function prospect(array $h, array $data = []): int
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/backoffice/crm/accounts', $data + ['name' => 'Pharmacie ' . uniqid(), 'city' => 'Brazzaville'], $h)->assertCreated()->json('account.id');
    }

    /** Requête au nom d'un membre précis (le garde garde sinon l'utilisateur précédent). */
    private function req(string $method, string $path, array $data, array $h)
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, '/api/backoffice' . $path, $data, $h);
    }

    public function test_un_commercial_ne_voit_que_ses_fiches(): void
    {
        $a = $this->login($this->member('commercial', 'Alice'));
        $bob = $this->member('commercial', 'Bob');
        $b = $this->login($bob);
        $boss = $this->login($this->member('superviseur_commercial'));
        $id = $this->prospect($a, ['name' => 'Pharmacie du Plateau', 'phone' => '06 123 45 67']);
        $this->req('POST', "/crm/accounts/{$id}/followups", ['type' => 'appel', 'due_at' => now()->addDay()->toIso8601String()], $a)->assertCreated();
        $followup = CrmFollowup::first()->id;

        $this->req('GET', '/crm/accounts', [], $a)->assertOk()->assertJsonPath('total', 1);
        $this->req('GET', '/crm/accounts', [], $b)->assertOk()->assertJsonPath('total', 0);
        foreach ([['GET', "/crm/accounts/{$id}"], ['PATCH', "/crm/accounts/{$id}", ['name' => 'Volée']], ['POST', "/crm/accounts/{$id}/stage", ['stage' => 'contacte']], ['POST', "/crm/accounts/{$id}/activities", ['type' => 'note', 'body' => 'x']],
            ['POST', "/crm/followups/{$followup}/complete", ['outcome' => 'joint']], ['PATCH', "/crm/followups/{$followup}", ['cancel' => true]]] as $r) {
            $this->req($r[0], $r[1], $r[2] ?? [], $b)->assertNotFound();
        }
        $this->req('GET', '/crm/followups?scope=upcoming', [], $b)->assertJsonPath('total', 0);
        $this->assertSame(0, array_sum(array_column($this->req('GET', '/crm/pipeline', [], $b)->json('columns'), 'count')));

        // Même numéro, autre écriture : refusé, avec le nom du commercial qui suit déjà la pharmacie.
        $this->req('POST', '/crm/accounts', ['name' => 'Plateau bis', 'phone' => '+242 06 123 4567'], $b)->assertUnprocessable()->assertJsonValidationErrors('phone')
            ->assertJsonPath('errors.phone.0', 'Ce numéro est déjà suivi : Pharmacie du Plateau (Alice).');

        // Le superviseur voit tout et réattribue ; les relances suivent ; un commercial ne le peut pas.
        $this->req('GET', "/crm/accounts/{$id}", [], $boss)->assertOk();
        $this->req('POST', "/crm/accounts/{$id}/assign", ['owner_id' => $bob->id], $a)->assertForbidden();
        $this->req('POST', "/crm/accounts/{$id}/assign", ['owner_id' => $this->member('finance')->id], $boss)->assertUnprocessable();
        $this->req('POST', "/crm/accounts/{$id}/assign", ['owner_id' => $bob->id], $boss)->assertOk();
        $this->req('GET', "/crm/accounts/{$id}", [], $b)->assertOk()->assertJsonPath('account.owner.name', 'Bob');
        $this->req('GET', "/crm/accounts/{$id}", [], $a)->assertNotFound();
        $this->assertSame($bob->id, CrmFollowup::first()->assigned_to);
        $this->assertTrue(StaffNotification::where('staff_user_id', $bob->id)->where('type', 'crm')->exists());

        // Les autres rôles n'ont pas accès au CRM.
        foreach (['support', 'finance', 'technique'] as $role) {
            $this->req('GET', '/crm/accounts', [], $this->login($this->member($role)))->assertForbidden();
        }
        // Le rapport d'équipe ne contourne pas la règle.
        $this->req('GET', '/reports/crm', [], $b)->assertForbidden();
        $this->assertArrayNotHasKey('crm', $this->req('GET', '/reports', [], $b)->json('types'));
        $this->req('GET', '/reports/crm', [], $boss)->assertOk();
    }

    public function test_etapes_echanges_et_relances(): void
    {
        $me = $this->member('commercial');
        $h = $this->login($me);
        $id = $this->prospect($h);
        $fresh = fn () => CrmAccount::find($id);

        // Une note n'est pas un contact ; deux tentatives sans réponse ; puis contact abouti.
        $this->req('POST', "/crm/accounts/{$id}/activities", ['type' => 'note', 'body' => 'Ouverte le samedi'], $h)->assertCreated();
        $this->assertNull($fresh()->last_contact_at);
        $this->req('POST', "/crm/accounts/{$id}/activities", ['type' => 'appel', 'outcome' => 'sans_reponse'], $h)->assertCreated();
        $this->req('POST', "/crm/accounts/{$id}/activities", ['type' => 'appel', 'outcome' => 'sans_reponse'], $h)->assertCreated();
        $this->assertSame(2, $fresh()->unanswered_count);
        $this->assertSame('nouveau', $fresh()->stage);
        $this->req('GET', '/crm/accounts?attention=no_response', [], $h)->assertJsonPath('total', 1);
        $this->req('GET', '/crm/accounts?attention=unplanned', [], $h)->assertJsonPath('total', 1);
        $this->req('POST', "/crm/accounts/{$id}/activities", ['type' => 'visite', 'outcome' => 'interesse', 'body' => 'Bon accueil', 'next' => ['type' => 'rendez_vous', 'due_at' => now()->addDays(2)->toIso8601String(), 'note' => 'Démonstration']], $h)->assertCreated();
        $this->assertSame([0, 'contacte'], [$fresh()->unanswered_count, $fresh()->stage]);
        $this->assertNotNull($fresh()->last_contact_at);
        $this->req('GET', '/crm/accounts?attention=unplanned', [], $h)->assertJsonPath('total', 0);
        $this->req('POST', "/crm/accounts/{$id}/activities", ['type' => 'visite'], $h)->assertUnprocessable();
        $this->req('POST', "/crm/accounts/{$id}/followups", ['type' => 'appel', 'due_at' => now()->subDay()->toIso8601String()], $h)->assertUnprocessable();

        // Rappel 30 minutes avant, une seule fois ; puis en retard ; puis terminée.
        $f = CrmFollowup::firstWhere('crm_account_id', $id);
        $this->artisan('crm:remind');
        $this->assertSame(0, StaffNotification::where('staff_user_id', $me->id)->count());
        $this->travelTo($f->due_at->copy()->subMinutes(20));
        $this->artisan('crm:remind');
        $this->artisan('crm:remind');
        $this->assertSame(1, StaffNotification::where('staff_user_id', $me->id)->where('message', 'Démonstration')->count());
        $this->travelTo($f->due_at->copy()->addHour());
        $h = $this->login($me);
        $this->req('GET', '/crm/followups?scope=overdue', [], $h)->assertJsonPath('total', 1)->assertJsonPath('counts.overdue', 1)->assertJsonPath('counts.today', 0);
        $this->artisan('crm:remind --overdue');
        $this->assertTrue(StaffNotification::where('staff_user_id', $me->id)->where('title', 'Relances en retard')->exists());
        $this->req('POST', "/crm/followups/{$f->id}/complete", ['outcome' => 'interesse', 'result' => 'Présentation faite'], $h)->assertOk();
        $this->req('POST', "/crm/followups/{$f->id}/complete", ['outcome' => 'joint'], $h)->assertUnprocessable();
        $this->req('GET', "/crm/accounts/{$id}", [], $h)->assertJsonPath('activities.0.body', 'Présentation faite')->assertJsonPath('activities.0.type', 'rendez_vous');

        // « Partenaire actif » passe par l'inscription ; l'abandon exige un motif et annule les relances.
        $this->req('POST', "/crm/accounts/{$id}/stage", ['stage' => 'actif'], $h)->assertUnprocessable();
        $this->req('POST', "/crm/accounts/{$id}/stage", ['stage' => 'arrete'], $h)->assertUnprocessable();
        $this->req('POST', "/crm/accounts/{$id}/followups", ['type' => 'appel', 'due_at' => now()->addDay()->toIso8601String()], $h)->assertCreated();
        $this->req('POST', "/crm/accounts/{$id}/stage", ['stage' => 'arrete', 'reason' => 'Officine fermée'], $h)->assertOk();
        $this->assertSame(0, CrmFollowup::where('status', 'pending')->count());
        $this->assertTrue(StaffAuditLog::where('action', 'crm.stage_changed')->where('reason', 'Officine fermée')->exists());
    }

    public function test_inscription_suspension_et_import_des_pharmacies(): void
    {
        $commercial = $this->member('commercial', 'Alice');
        $h = $this->login($commercial);
        $admin = $this->member('admin_general');
        $id = $this->prospect($h, ['name' => 'Pharmacie Moungali', 'phone' => '05 555 12 34']);
        $this->req('POST', "/crm/accounts/{$id}/stage", ['stage' => 'accepte'], $h)->assertOk();
        $this->assertTrue(StaffNotification::where('staff_user_id', $admin->id)->where('title', 'Pharmacie à inscrire')->exists());

        $ah = $this->login($admin);
        $shop = $this->req('POST', '/pharmacies', ['name' => 'Pharmacie Moungali', 'address' => '3 rue Mbochi', 'city' => 'Brazzaville', 'phone' => '05 555 12 34', 'owner_name' => 'Dr Okemba', 'owner_email' => 'okemba@test.cg', 'crm_account_id' => $id], $ah)->assertCreated()->json('pharmacy.id');
        $a = CrmAccount::find($id);
        $this->assertSame([$shop, 'actif', $commercial->id], [$a->shop_id, $a->stage, $a->owner_id]);
        $this->assertNotNull($a->integrated_at);
        $this->assertSame(1, CrmAccount::count(), 'pas de doublon');

        $this->req('POST', "/pharmacies/{$shop}/suspend", ['reason' => 'Licence expirée'], $ah)->assertOk();
        $this->assertSame(['arrete', 'Licence expirée'], [$a->fresh()->stage, $a->fresh()->closed_reason]);
        $this->req('POST', "/pharmacies/{$shop}/reactivate", ['reason' => 'Licence renouvelée'], $ah)->assertOk();
        $this->assertSame('actif', $a->fresh()->stage);

        // Pharmacie inscrite avant le CRM : importée une seule fois, avec ses coordonnées.
        $old = $this->seller()->shop;
        $old->forceFill(['verification_status' => 'verified', 'description' => "Adresse : 1 av. Foch, Centre, Pointe-Noire\nTéléphone : 06 600 00 01"])->save();
        $this->req('POST', '/crm/import-pharmacies', [], $h)->assertForbidden();
        $this->req('POST', '/crm/import-pharmacies', [], $ah)->assertOk();
        $this->artisan('crm:import-shops')->assertSuccessful();
        $this->assertSame(1, CrmAccount::where('shop_id', $old->id)->count());
        $partner = CrmAccount::firstWhere('shop_id', $old->id);
        $this->assertSame(['actif', 'Pointe-Noire', '242066000001'], [$partner->stage, $partner->city, $partner->phone_e164]);
        $this->req('GET', '/crm/accounts?kind=partners', [], $ah)->assertJsonPath('total', 2);
    }

    public function test_statistiques_par_commercial(): void
    {
        $alice = $this->member('commercial', 'Alice');
        $h = $this->login($alice);
        $bh = $this->login($this->member('commercial', 'Bob'));
        $lost = $this->prospect($h);
        $this->prospect($bh);
        $this->req('POST', "/crm/accounts/{$lost}/activities", ['type' => 'appel', 'outcome' => 'joint'], $h)->assertCreated();
        $this->req('POST', "/crm/accounts/{$lost}/stage", ['stage' => 'arrete', 'reason' => 'Refus'], $h)->assertOk();

        $mine = $this->req('GET', '/crm/stats', [], $h)->assertOk();
        $this->assertSame(['created' => 1, 'contacts' => 1, 'won' => 0, 'lost' => 1, 'success_rate' => 0, 'overdue' => 0], $mine->json('crm'));
        $this->assertSame(['Alice'], array_column($mine->json('staff'), 'name'));
        $all = $this->req('GET', '/crm/stats', [], $this->login($this->member('superviseur_commercial', 'Chef')))->assertOk();
        $this->assertSame(2, $all->json('crm.created'));
        $this->assertSame(['Alice', 'Bob'], array_column($all->json('staff'), 'name'));
    }
}
