<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Rôles et permissions → « Personnes qui ont ce rôle » : attribuer et retirer un rôle. */
class RoleMembersTest extends PharmaTestCase
{
    use CreatesShopData;

    private function login(StaffUser $s): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token');

        return $this->backofficeHeaders($token);
    }

    private function staff(?string $role): StaffUser
    {
        return StaffUser::create(['name' => 'Agent ' . $role, 'email' => ($role ?? 'x') . uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => $role ? Role::where('slug', $role)->value('id') : null, 'active' => true]);
    }

    private function role(string $slug): int
    {
        return Role::where('slug', $slug)->value('id');
    }

    public function test_attribuer_et_retirer_un_role_muzaya(): void
    {
        $boss = $this->staff('super_admin');
        $h = $this->login($boss);
        $finance = $this->role('finance');

        // Personne inconnue sans nom ni mot de passe : refus clair.
        $this->postJson("/api/backoffice/roles/{$finance}/members", ['email' => 'nouveau@pc.test', 'reason' => 'Arrivée'], $h)
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'password']);

        // Nouvelle personne : compte créé avec ce rôle.
        $this->postJson("/api/backoffice/roles/{$finance}/members", ['email' => 'Nouveau@pc.test', 'name' => 'Awa Finance', 'password' => 'Provisoire123', 'reason' => 'Arrivée au pôle finance'], $h)->assertCreated();
        $awa = StaffUser::where('email', 'nouveau@pc.test')->firstOrFail();
        $this->assertSame($finance, $awa->role_id);

        // Compte existant : il change de pôle et doit se reconnecter.
        $support = $this->staff('support');
        $hs = $this->login($support);
        $this->postJson("/api/backoffice/roles/{$finance}/members", ['email' => $support->email, 'reason' => 'Mutation'], $h)->assertCreated();
        $this->assertSame($finance, $support->fresh()->role_id);
        $this->assertSame(0, $support->tokens()->count());

        $members = $this->getJson("/api/backoffice/roles/{$finance}/members", $h)->assertOk()->json('members');
        $this->assertEqualsCanonicalizing([$awa->id, $support->id], array_column($members, 'id'));

        // Retirer : plus de rôle, motif obligatoire, tracé.
        $this->deleteJson("/api/backoffice/roles/{$finance}/members/{$awa->id}", [], $h)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->deleteJson("/api/backoffice/roles/{$finance}/members/{$awa->id}", ['reason' => 'Départ'], $h)->assertOk();
        $this->assertNull($awa->fresh()->role_id);
        $this->assertSame(2, StaffAuditLog::where('action', 'role.member_added')->count());
        $this->assertSame(1, StaffAuditLog::where('action', 'role.member_removed')->count());

        // Pas sur soi-même, et il reste toujours un super administrateur.
        $super = $this->role('super_admin');
        $this->postJson("/api/backoffice/roles/{$finance}/members", ['email' => $boss->email, 'reason' => 'Test'], $h)->assertStatus(422);
        $this->deleteJson("/api/backoffice/roles/{$super}/members/{$boss->id}", ['reason' => 'Test'], $h)->assertStatus(422);
    }

    public function test_attribuer_un_role_d_officine(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $h = $this->login($this->staff('super_admin'));
        $caissier = $this->role('caissier');

        // La pharmacie est obligatoire pour un rôle d'officine.
        $this->postJson("/api/backoffice/roles/{$caissier}/members", ['email' => 'caisse@pc.test', 'name' => 'Jean Caisse', 'password' => 'Provisoire123', 'reason' => 'Embauche'], $h)
            ->assertUnprocessable()->assertJsonValidationErrors('shop_id');
        $this->postJson("/api/backoffice/roles/{$caissier}/members", ['email' => 'caisse@pc.test', 'name' => 'Jean Caisse', 'password' => 'Provisoire123', 'shop_id' => $shop->id, 'reason' => 'Embauche'], $h)->assertCreated();

        $members = $this->getJson("/api/backoffice/roles/{$caissier}/members", $h)->assertOk()->json('members');
        $this->assertCount(1, $members);
        $this->assertSame('Jean Caisse', $members[0]['name']);
        $this->assertSame($shop->id, $members[0]['pharmacy']['id']);

        // Le même compte peut changer de rôle dans cette pharmacie (une seule affectation par pharmacie).
        $this->postJson("/api/backoffice/roles/{$this->role('gestionnaire')}/members", ['email' => 'caisse@pc.test', 'shop_id' => $shop->id, 'reason' => 'Promotion'], $h)->assertCreated();
        $this->assertSame(1, StaffPharmacy::where('shop_id', $shop->id)->count());
        $this->assertCount(0, $this->getJson("/api/backoffice/roles/{$caissier}/members", $h)->json('members'));

        // Un super administrateur ne reçoit pas de rôle d'officine.
        $other = $this->staff('super_admin');
        $this->postJson("/api/backoffice/roles/{$caissier}/members", ['email' => $other->email, 'shop_id' => $shop->id, 'reason' => 'Test'], $h)->assertStatus(422);

        // Retirer l'affectation.
        $m = StaffPharmacy::where('shop_id', $shop->id)->firstOrFail();
        $this->deleteJson("/api/backoffice/roles/{$this->role('gestionnaire')}/members/{$m->id}", ['reason' => 'Fin de contrat'], $h)->assertOk();
        $this->assertSame(0, StaffPharmacy::where('shop_id', $shop->id)->count());
    }

    public function test_sans_droit_de_gestion_des_comptes_refus(): void
    {
        $h = $this->login($this->staff('support'));
        $finance = $this->role('finance');
        $this->getJson("/api/backoffice/roles/{$finance}/members", $h)->assertForbidden();
        $this->postJson("/api/backoffice/roles/{$finance}/members", ['email' => 'x@pc.test', 'name' => 'X', 'password' => 'Provisoire123', 'reason' => 'Test'], $h)->assertForbidden();
    }

    public function test_chacun_voit_son_perimetre_le_titulaire_toute_sa_pharmacie(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $other = $this->seller()->shop;
        $add = fn (string $role) => tap($this->staff(null), fn ($s) => StaffPharmacy::create(['staff_user_id' => $s->id, 'shop_id' => $shop->id, 'role_id' => $this->role($role), 'active' => true]));

        // Le titulaire a tout dans SA pharmacie, même une permission absente de son rôle (module ajouté plus tard).
        $tit = $add('titulaire');
        \Illuminate\Support\Facades\DB::connection('backoffice')->table('permission_role')->where('role_id', $this->role('titulaire'))->delete();
        $all = \App\Models\Backoffice\Permission::where('scope', Role::PHARMACY)->pluck('slug')->sort()->values()->all();
        $this->assertSame($all, collect($tit->pharmacyPermissions($shop->id))->sort()->values()->all());
        $this->assertSame([], $tit->pharmacyPermissions($other->id));
        $h = $this->login($tit);
        $this->getJson("/api/backoffice/officine/{$shop->id}/purchasing/summary", $h)->assertOk();
        $this->getJson("/api/backoffice/officine/{$other->id}/purchasing/summary", $h)->assertForbidden();
        $this->getJson('/api/backoffice/roles', $h)->assertForbidden();

        // Le caissier ne voit que ce que son rôle permet.
        $h = $this->login($add('caissier'));
        $this->getJson("/api/backoffice/officine/{$shop->id}/purchasing/summary", $h)->assertForbidden();

        // On ne peut pas retirer de permission au titulaire.
        $h = $this->login($this->staff('super_admin'));
        $this->patchJson('/api/backoffice/roles/' . $this->role('titulaire'), ['permissions' => []], $h)->assertStatus(422);
    }
}
