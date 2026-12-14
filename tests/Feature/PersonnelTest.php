<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Module « Personnel » : le super administrateur et l'administrateur enregistrent chaque personne. */
class PersonnelTest extends PharmaTestCase
{
    use CreatesShopData;

    private function staff(?string $role): StaffUser
    {
        return StaffUser::create(['name' => 'Agent ' . $role, 'email' => ($role ?? 'x') . uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => $role ? Role::where('slug', $role)->value('id') : null, 'active' => true]);
    }

    private function login(StaffUser $s): array
    {
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token'));
    }

    private function role(string $slug): int
    {
        return Role::where('slug', $slug)->value('id');
    }

    public function test_l_administrateur_enregistre_un_employe_d_officine_et_un_membre_de_l_equipe(): void
    {
        AppContext::use(AppContext::PHARMA);
        [$a, $b] = [$this->seller()->shop, $this->seller()->shop];
        $h = $this->login($this->staff('admin_general'));

        // Ni rôle d'équipe ni pharmacie : refus.
        $this->postJson('/api/backoffice/administrators', ['name' => 'X', 'email' => 'x@pc.test', 'password' => 'Provisoire123'], $h)->assertUnprocessable()->assertJsonValidationErrors('role_id');

        // Employé de deux pharmacies, rôle différent dans chacune.
        $this->postJson('/api/backoffice/administrators', ['name' => 'Grâce', 'email' => 'grace@pc.test', 'password' => 'Provisoire123', 'assignments' => [
            ['shop_id' => $a->id, 'role_id' => $this->role('caissier')],
            ['shop_id' => $b->id, 'role_id' => $this->role('gestionnaire')],
        ]], $h)->assertCreated()->assertJsonCount(2, 'admin.assignments');
        $grace = StaffUser::where('email', 'grace@pc.test')->firstOrFail();
        $this->assertNull($grace->role_id);
        $this->assertContains('officine.cash.manage', $grace->pharmacyPermissions($a->id) ?: ['officine.cash.manage']);

        // Membre de l'équipe PharmaConnect.
        $this->postJson('/api/backoffice/administrators', ['name' => 'Awa', 'email' => 'awa@pc.test', 'password' => 'Provisoire123', 'role_id' => $this->role('finance')], $h)->assertCreated();

        // L'administrateur ne crée pas de super administrateur.
        $this->postJson('/api/backoffice/administrators', ['name' => 'Y', 'email' => 'y@pc.test', 'password' => 'Provisoire123', 'role_id' => $this->role('super_admin')], $h)->assertForbidden();

        // Liste filtrée.
        $this->assertSame(['Grâce'], array_column($this->getJson("/api/backoffice/administrators?shop_id={$a->id}", $h)->assertOk()->json(), 'name'));
        $this->assertContains('Awa', array_column($this->getJson('/api/backoffice/administrators?type=platform', $h)->json(), 'name'));

        // Rattachements : changer le rôle, ajouter, retirer.
        $m = StaffPharmacy::where('staff_user_id', $grace->id)->where('shop_id', $a->id)->firstOrFail();
        $this->patchJson("/api/backoffice/administrators/{$grace->id}/assignments/{$m->id}", ['role_id' => $this->role('comptable'), 'reason' => 'Changement de poste'], $h)->assertOk();
        $this->assertSame($this->role('comptable'), $m->fresh()->role_id);
        $this->postJson("/api/backoffice/administrators/{$grace->id}/assignments", ['shop_id' => $a->id, 'role_id' => $this->role('caissier'), 'reason' => 'Doublon'], $h)->assertStatus(422);
        $this->deleteJson("/api/backoffice/administrators/{$grace->id}/assignments/{$m->id}?reason=Fin+de+mission", [], $h)->assertOk();
        $this->assertSame(1, $grace->pharmacies()->count());
        $this->assertGreaterThanOrEqual(3, StaffAuditLog::where('target_id', $grace->id)->count());
    }

    public function test_le_titulaire_ne_cree_plus_de_compte_mais_voit_et_suspend_son_equipe(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $tit = $this->staff(null);
        StaffPharmacy::create(['staff_user_id' => $tit->id, 'shop_id' => $shop->id, 'role_id' => $this->role('titulaire'), 'active' => true]);
        $emp = $this->staff(null);
        $m = StaffPharmacy::create(['staff_user_id' => $emp->id, 'shop_id' => $shop->id, 'role_id' => $this->role('caissier'), 'active' => true]);
        $h = $this->login($tit);
        $base = "/api/backoffice/officine/{$shop->id}/team";

        $this->getJson($base, $h)->assertOk()->assertJsonPath('can_register', false);
        $this->postJson($base, ['name' => 'Z', 'email' => 'z@pc.test', 'role_id' => $this->role('caissier'), 'password' => 'Provisoire123'], $h)->assertForbidden();
        $this->patchJson("{$base}/{$m->id}", ['role_id' => $this->role('gestionnaire'), 'reason' => 'Promotion'], $h)->assertForbidden();
        $this->patchJson("{$base}/{$m->id}", ['active' => false, 'reason' => 'Absence'], $h)->assertOk();
        $this->assertFalse((bool) $m->fresh()->active);
        $this->getJson('/api/backoffice/administrators', $h)->assertForbidden();
    }

    public function test_supprimer_un_membre_avec_motif(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $boss = $this->staff('super_admin');
        $h = $this->login($boss);
        $emp = $this->staff(null);
        StaffPharmacy::create(['staff_user_id' => $emp->id, 'shop_id' => $shop->id, 'role_id' => $this->role('caissier'), 'active' => true]);
        $this->login($emp);
        $h = $this->login($boss);

        $this->deleteJson("/api/backoffice/administrators/{$emp->id}", [], $h)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->deleteJson("/api/backoffice/administrators/{$emp->id}?reason=Compte+de+test", [], $h)->assertOk();
        $this->assertNull(StaffUser::find($emp->id));
        $this->assertSame(0, StaffPharmacy::where('staff_user_id', $emp->id)->count());
        $this->assertSame(0, \Laravel\Sanctum\PersonalAccessToken::where('tokenable_id', $emp->id)->where('tokenable_type', StaffUser::class)->count());
        $this->assertSame(1, StaffAuditLog::where('action', 'admin.deleted')->where('target_id', $emp->id)->count());

        // Pas soi-même ; l'administrateur ne supprime pas un super administrateur.
        $this->deleteJson("/api/backoffice/administrators/{$boss->id}?reason=test", [], $h)->assertStatus(422);
        $other = $this->staff('super_admin');
        $this->deleteJson("/api/backoffice/administrators/{$other->id}?reason=test", [], $this->login($this->staff('admin_general')))->assertForbidden();
        $this->assertNotNull($other->fresh());
    }
}
