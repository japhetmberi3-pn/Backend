<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Audit de sécurité du 07/12/2026 : chaque test correspond à une faille corrigée
 * ou à une tentative d'attaque sur les routes ajoutées (back-office, pages publiques,
 * carte, itinéraire, recherche d'adresse).
 */
class SecurityAuditTest extends PharmaTestCase
{
    use CreatesShopData;

    private function staff(string $role, string $password = 'MotDePasse123'): StaffUser
    {
        return StaffUser::create([
            'name' => 'Agent ' . $role, 'email' => $role . uniqid() . '@muzaya.test',
            'password' => $password, 'role_id' => Role::where('slug', $role)->value('id'),
        ]);
    }

    private function as(StaffUser $staff): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token');

        return $this->backofficeHeaders($token);
    }

    /** Rôle sur mesure qui gère les comptes administrateurs sans être super administrateur. */
    private function accountManager(): StaffUser
    {
        $role = Role::create(['slug' => 'gestion_comptes', 'name' => 'Gestion des comptes']);
        $role->permissions()->sync(\App\Models\Backoffice\Permission::whereIn('slug', ['admins.manage', 'roles.manage'])->pluck('id'));

        return StaffUser::create(['name' => 'Gestionnaire', 'email' => 'gc' . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => $role->id]);
    }

    /* ---------- Faille 1 : produits masqués encore commandables par l'API ---------- */

    public function test_on_ne_peut_pas_commander_un_produit_archive_ou_d_une_pharmacie_suspendue(): void
    {
        AppContext::use(AppContext::PHARMA);
        $client = $this->client();
        $archived = $this->productOf($this->seller(), ['stock' => 10]);
        $archived->forceFill(['archived_at' => now()])->save();
        $suspended = $this->productOf($this->seller(), ['stock' => 10]);
        $suspended->shop->forceFill(['account_status' => 'suspended'])->save();

        foreach ([$archived, $suspended] as $product) {
            $this->actingAs($client, 'sanctum')->postJson('/api/orders', [
                'order_type' => 'purchase', 'payment_method' => 'cash_on_delivery',
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
            ], $this->pharmaHeaders())->assertUnprocessable()->assertJsonPath('message', 'Ce produit n’est plus disponible à la vente.');
            $this->assertSame(10, $product->fresh()->stock);
        }
        $this->assertSame(0, \App\Models\Order::count());
    }

    public function test_on_ne_peut_pas_ajouter_au_panier_un_produit_masque(): void
    {
        AppContext::use(AppContext::PHARMA);
        $product = $this->productOf($this->seller());
        $product->forceFill(['archived_at' => now()])->save();

        $this->actingAs($this->client(), 'sanctum')
            ->postJson('/api/cart', ['product_id' => $product->id, 'quantity' => 1], $this->pharmaHeaders())->assertUnprocessable();
        $this->assertSame(0, \App\Models\CartItem::count());
    }

    /* ---------- Faille 2 : prise de contrôle d'un super administrateur ---------- */

    public function test_un_gestionnaire_de_comptes_ne_peut_pas_prendre_la_main_sur_un_super_admin(): void
    {
        $super = $this->staff('super_admin');
        $headers = $this->as($this->accountManager());
        $editeur = Role::where('slug', 'commercial')->value('id');

        $this->postJson("/api/backoffice/administrators/{$super->id}/password", ['password' => 'Piratage12345', 'reason' => 'test'], $headers)->assertForbidden();
        $this->patchJson("/api/backoffice/administrators/{$super->id}", ['active' => false, 'reason' => 'test'], $headers)->assertForbidden();
        $this->patchJson("/api/backoffice/administrators/{$super->id}", ['role_id' => $editeur, 'reason' => 'test'], $headers)->assertForbidden();

        $super->refresh();
        $this->assertTrue(Hash::check('MotDePasse123', $super->password));
        $this->assertTrue((bool) $super->active);
        $this->assertTrue($super->isSuperAdmin());
    }

    public function test_seul_un_super_admin_accorde_la_gestion_des_comptes_ou_des_roles(): void
    {
        $headers = $this->as($this->accountManager());
        $support = Role::where('slug', 'support')->firstOrFail();

        $this->postJson('/api/backoffice/roles', ['name' => 'Cheval de Troie', 'permissions' => ['users.view', 'admins.manage']], $headers)->assertForbidden();
        $this->patchJson("/api/backoffice/roles/{$support->id}", ['permissions' => ['users.view', 'roles.manage']], $headers)->assertForbidden();
        $this->assertNotContains('roles.manage', $support->permissions()->pluck('slug')->all());

        // Un super administrateur, lui, le peut.
        $this->postJson('/api/backoffice/roles', ['name' => 'Adjoint', 'permissions' => ['admins.manage']], $this->as($this->staff('super_admin')))->assertCreated();
    }

    public function test_un_super_admin_gere_toujours_les_autres_super_admins(): void
    {
        $other = $this->staff('super_admin');
        $this->postJson("/api/backoffice/administrators/{$other->id}/password", ['password' => 'NouveauMdp2026', 'reason' => 'Oubli'], $this->as($this->staff('super_admin')))->assertOk();
    }

    /* ---------- Attaques sur les nouvelles routes publiques ---------- */

    public function test_la_position_ne_permet_pas_de_modifier_d_autres_champs_de_la_pharmacie(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $shop = $seller->shop;
        $victim = $this->seller();

        $this->actingAs($seller, 'sanctum')->patchJson('/api/shop/location', [
            'latitude' => -4.27, 'longitude' => 15.28,
            'user_id' => $victim->id, 'name' => 'Renommée', 'account_status' => 'active', 'verification_status' => 'verified',
        ], $this->pharmaHeaders())->assertOk();

        $shop->refresh();
        $this->assertSame($seller->id, $shop->user_id);
        $this->assertNotSame('Renommée', $shop->name);
        $this->assertSame(-4.27, $shop->latitude);
    }

    public function test_l_itineraire_n_appelle_que_le_service_prevu_et_refuse_les_parametres_pieges(): void
    {
        AppContext::use(AppContext::PHARMA);
        Http::fake(['*' => Http::response(['code' => 'NoRoute'], 400)]);
        $h = $this->pharmaHeaders();
        $ok = 'from_lat=-4.26&from_lng=15.24&to_lat=-4.27&to_lng=15.28';

        $this->getJson("/api/route?{$ok}&mode=" . urlencode('car/../../../etc'), $h)->assertUnprocessable()->assertJsonValidationErrors('mode');
        $this->getJson('/api/route?from_lat=' . urlencode('1;DROP TABLE shops') . '&from_lng=1&to_lat=1&to_lng=1', $h)->assertUnprocessable();
        $this->getJson('/api/route?from_lat=91&from_lng=15&to_lat=-4&to_lng=15', $h)->assertUnprocessable();
        $this->getJson("/api/route?{$ok}", $h)->assertUnprocessable(); // NoRoute

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://routing.openstreetmap.de/routed-car/route/v1/driving/15.2400,-4.2600;15.2800,-4.2700'));
    }

    public function test_les_routes_publiques_externes_sont_limitees_en_debit(): void
    {
        AppContext::use(AppContext::PHARMA);
        Http::fake(['*' => Http::response(['code' => 'NoRoute'], 400)]);
        $h = $this->pharmaHeaders();

        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/api/route?from_lat=-4.26&from_lng=15.24&to_lat=-4.27&to_lng=15.' . (280 + $i), $h)->assertUnprocessable();
        }
        $this->getJson('/api/route?from_lat=-4.26&from_lng=15.24&to_lat=-4.27&to_lng=15.4', $h)->assertStatus(429);
    }

    public function test_la_recherche_d_adresse_refuse_les_requetes_abusives(): void
    {
        AppContext::use(AppContext::PHARMA);
        Http::fake();
        $seller = $this->seller();

        $this->actingAs($seller, 'sanctum')->getJson('/api/geocode?q=' . str_repeat('a', 201), $this->pharmaHeaders())->assertUnprocessable();
        $this->actingAs($seller, 'sanctum')->getJson('/api/geocode?q=ab', $this->pharmaHeaders())->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_les_pages_publiques_n_exposent_aucun_champ_interne(): void
    {
        AppContext::use(AppContext::PHARMA);
        $product = $this->productOf($this->seller());
        $product->shop->forceFill(['verification_note' => 'note interne', 'verified_by' => 'Équipe', 'suspension_reason' => 'x'])->save();
        $h = $this->pharmaHeaders();

        $payloads = [
            $this->getJson('/api/shops', $h)->json('0'),
            $this->getJson("/api/shops/{$product->shop_id}", $h)->json(),
            $this->getJson("/api/products/{$product->id}", $h)->json('shop'),
            $this->getJson('/api/products/browse', $h)->json('data.0.shop'),
        ];
        foreach ($payloads as $data) {
            foreach (['verification_note', 'verified_by', 'suspension_reason', 'password', 'remember_token'] as $field) {
                $this->assertArrayNotHasKey($field, $data);
            }
        }
        $sitemap = json_encode($this->getJson('/api/seo/sitemap', $h)->json());
        $this->assertStringNotContainsString('note interne', $sitemap);
    }

    public function test_le_back_office_n_est_pas_accessible_avec_l_en_tete_du_site(): void
    {
        $token = $this->postJson('/api/backoffice/login', ['email' => $this->staff('super_admin')->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token');
        $this->app['auth']->forgetGuards();

        // Même jeton, mais envoyé comme le site PharmaConnect : refusé.
        $status = $this->getJson('/api/backoffice/me', ['X-App' => 'pharmaconnect', 'Authorization' => "Bearer {$token}"])->status();
        $this->assertContains($status, [401, 404]);
        $this->getJson('/api/user', ['X-App' => 'pharmaconnect', 'Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }
}
