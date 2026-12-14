<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Back-office unique multi-rôles et multi-pharmacies : isolation des données par pharmacie,
 * rôles d'officine, produits, stocks (lots, péremptions), commandes, équipe, réservations.
 */
class BackofficeOfficineTest extends PharmaTestCase
{
    use CreatesShopData;

    private function shopWithProduct(array $product = []): array
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $p = $this->productOf($seller, $product + ['stock' => 10, 'dci' => 'Paracétamol', 'dosage' => '500 mg', 'form' => 'Comprimé', 'laboratory' => 'Sanofi']);

        return [$seller->shop, $p];
    }

    private function member(Shop $shop, string $role, ?StaffUser $staff = null): StaffUser
    {
        $staff ??= StaffUser::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@officine.test', 'password' => 'MotDePasse123', 'role_id' => null]);
        StaffPharmacy::create(['staff_user_id' => $staff->id, 'shop_id' => $shop->id, 'role_id' => Role::where('slug', $role)->value('id')]);

        return $staff;
    }

    private function platform(string $role): StaffUser
    {
        return StaffUser::create(['name' => 'MUZAYA ' . $role, 'email' => $role . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
    }

    private function as(StaffUser $staff): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token');

        return $this->backofficeHeaders($token);
    }

    /* ---------- Isolation des données (§17, §19) ---------- */

    public function test_une_pharmacie_ne_voit_jamais_les_donnees_d_une_autre(): void
    {
        [$a, $productA] = $this->shopWithProduct();
        [$b, $productB] = $this->shopWithProduct();
        $h = $this->as($this->member($a, 'titulaire'));

        $this->getJson("/api/backoffice/officine/{$a->id}/products", $h)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $productA->id);
        foreach (['', '/dashboard', '/products', '/stock/movements', '/stock/batches', '/orders', '/team'] as $path) {
            $this->getJson("/api/backoffice/officine/{$b->id}{$path}", $h)->assertForbidden();
        }
        // Le produit de B, demandé via l'espace de A : introuvable.
        $this->patchJson("/api/backoffice/officine/{$a->id}/products/{$productB->id}", ['name' => 'Piraté'], $h)->assertNotFound();
        $this->postJson("/api/backoffice/officine/{$a->id}/stock/movements", ['type' => 'sortie', 'product_id' => $productB->id, 'quantity' => 5, 'note' => 'test'], $h)->assertNotFound();
        $this->assertSame(10, $productB->fresh()->stock);
        $this->assertNotSame('Piraté', $productB->fresh()->name);
        // Pharmacie inexistante : même réponse qu'un refus.
        $this->getJson('/api/backoffice/officine/999999/products', $h)->assertForbidden();
    }

    public function test_un_employe_d_officine_n_accede_pas_aux_modules_muzaya(): void
    {
        [$a] = $this->shopWithProduct();
        $staff = $this->member($a, 'titulaire');
        $h = $this->as($staff);

        $me = $this->getJson('/api/backoffice/me', $h)->assertOk();
        $this->assertFalse($me->json('user.platform'));
        $this->assertSame([], $me->json('user.permissions'));
        $this->assertSame($a->id, $me->json('user.pharmacies.0.id'));
        $this->assertSame('titulaire', $me->json('user.pharmacies.0.role.slug'));

        foreach (['/dashboard', '/pharmacies', '/users', '/products', '/orders', '/administrators', '/audit'] as $path) {
            $this->getJson("/api/backoffice{$path}", $h)->assertForbidden();
        }
    }

    public function test_chaque_role_d_officine_n_a_que_ses_permissions(): void
    {
        [$a, $p] = $this->shopWithProduct();
        $mvt = ['type' => 'entree', 'product_id' => $p->id, 'quantity' => 5, 'lot_number' => 'L1', 'expiry_date' => now()->addYear()->toDateString()];

        $caissier = $this->as($this->member($a, 'caissier'));
        $this->getJson("/api/backoffice/officine/{$a->id}/orders", $caissier)->assertOk();
        $this->postJson("/api/backoffice/officine/{$a->id}/stock/movements", $mvt, $caissier)->assertForbidden();
        $this->getJson("/api/backoffice/officine/{$a->id}/team", $caissier)->assertForbidden();

        $preparateur = $this->as($this->member($a, 'preparateur'));
        $this->getJson("/api/backoffice/officine/{$a->id}/dashboard", $preparateur)->assertForbidden();
        $this->postJson("/api/backoffice/officine/{$a->id}/products", ['name' => 'X', 'price' => 1], $preparateur)->assertForbidden();

        $gestionnaire = $this->as($this->member($a, 'gestionnaire'));
        $this->postJson("/api/backoffice/officine/{$a->id}/stock/movements", $mvt, $gestionnaire)->assertCreated();
        // Sans « finances », le tableau de bord ne montre pas le chiffre d'affaires.
        $this->getJson("/api/backoffice/officine/{$a->id}/dashboard", $gestionnaire)->assertOk()->assertJsonPath('kpis.revenue', null);

        $comptable = $this->as($this->member($a, 'comptable'));
        $this->assertIsNumeric($this->getJson("/api/backoffice/officine/{$a->id}/dashboard", $comptable)->assertOk()->json('kpis.revenue'));
        $this->patchJson("/api/backoffice/officine/{$a->id}/settings", ['phone' => '06 000 00 00'], $comptable)->assertForbidden();
    }

    public function test_muzaya_supervise_en_lecture_et_le_super_admin_agit(): void
    {
        [$a, $p] = $this->shopWithProduct();

        $support = $this->as($this->platform('support')); // pharmacies.view
        $this->getJson("/api/backoffice/officine/{$a->id}/products", $support)->assertOk();
        $this->getJson("/api/backoffice/officine/{$a->id}/dashboard", $support)->assertOk();
        $this->patchJson("/api/backoffice/officine/{$a->id}/products/{$p->id}", ['price' => 1], $support)->assertForbidden();

        $finance = $this->as($this->platform('finance')); // pas de pharmacies.view
        $this->getJson("/api/backoffice/officine/{$a->id}/products", $finance)->assertForbidden();

        $super = $this->as($this->platform('super_admin'));
        $this->patchJson("/api/backoffice/officine/{$a->id}/products/{$p->id}", ['price' => 1990], $super)->assertOk();
    }

    /* ---------- Produits (§7) ---------- */

    public function test_un_produit_n_est_mis_en_vente_qu_avec_une_fiche_reglementaire_complete(): void
    {
        [$a] = $this->shopWithProduct();
        $h = $this->as($this->member($a, 'titulaire'));

        $id = $this->postJson("/api/backoffice/officine/{$a->id}/products", ['name' => 'Coartem', 'price' => 4500], $h)->assertCreated()->json('product.id');
        $this->assertNotNull(Product::find($id)->archived_at);
        $this->postJson("/api/backoffice/officine/{$a->id}/products/{$id}/publish", ['on_sale' => true], $h)->assertUnprocessable()->assertJsonPath('message', 'Fiche réglementaire incomplète : DCI, Dosage, Forme, Laboratoire.');

        $this->patchJson("/api/backoffice/officine/{$a->id}/products/{$id}", ['dci' => 'Artéméther', 'dosage' => '20/120 mg', 'form' => 'Comprimé', 'laboratory' => 'Novartis'], $h)->assertOk();
        $this->postJson("/api/backoffice/officine/{$a->id}/products/{$id}/publish", ['on_sale' => true], $h)->assertOk();
        $this->assertNull(Product::find($id)->archived_at);
        $this->assertSame(0, Product::find($id)->stock); // le stock passe par une entrée
    }

    /* ---------- Stocks, lots et péremptions (§8) ---------- */

    public function test_entrees_sorties_inventaire_avec_lots_et_tracabilite(): void
    {
        [$a, $p] = $this->shopWithProduct(['stock' => 0]);
        $staff = $this->member($a, 'gestionnaire');
        $h = $this->as($staff);
        $url = "/api/backoffice/officine/{$a->id}/stock/movements";

        $this->postJson($url, ['type' => 'entree', 'product_id' => $p->id, 'quantity' => 10, 'lot_number' => 'LOT-B', 'expiry_date' => now()->addMonths(12)->toDateString()], $h)->assertCreated();
        $this->postJson($url, ['type' => 'entree', 'product_id' => $p->id, 'quantity' => 5, 'lot_number' => 'LOT-A', 'expiry_date' => now()->addMonths(2)->toDateString()], $h)->assertCreated();
        $this->assertSame(15, $p->fresh()->stock);

        // Sortie : motif obligatoire ; le lot qui périme le premier sort le premier (FEFO).
        $this->postJson($url, ['type' => 'sortie', 'product_id' => $p->id, 'quantity' => 7], $h)->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($url, ['type' => 'sortie', 'product_id' => $p->id, 'quantity' => 7, 'note' => 'Casse'], $h)->assertCreated();
        $this->assertSame(0, ProductBatch::where('lot_number', 'LOT-A')->value('remaining'));
        $this->assertSame(8, ProductBatch::where('lot_number', 'LOT-B')->value('remaining'));

        $this->postJson($url, ['type' => 'sortie', 'product_id' => $p->id, 'quantity' => 99, 'note' => 'Erreur'], $h)->assertUnprocessable();
        $this->postJson($url, ['type' => 'inventaire', 'product_id' => $p->id, 'quantity' => 6], $h)->assertCreated();
        $this->assertSame(6, $p->fresh()->stock);

        // Chaque mouvement : type, auteur, date.
        $last = StockMovement::where('product_id', $p->id)->latest('id')->first();
        $this->assertSame('inventaire', $last->reason);
        $this->assertSame('Gestionnaire (back-office)', $last->actor_name);
        $this->assertSame(['entree', 'entree', 'sortie', 'inventaire'], StockMovement::where('product_id', $p->id)->orderBy('id')->pluck('reason')->all());
        // Journal de l'officine.
        $this->assertSame($a->id, StaffAuditLog::where('action', 'officine.stock.sortie')->value('shop_id'));
        $this->getJson("/api/backoffice/officine/{$a->id}/stock/movements", $h)->assertOk()->assertJsonPath('total', 4);
    }

    public function test_un_lot_perime_ne_rentre_pas_et_les_alertes_de_peremption(): void
    {
        [$a, $p] = $this->shopWithProduct(['stock' => 0]);
        $h = $this->as($this->member($a, 'titulaire'));
        $url = "/api/backoffice/officine/{$a->id}/stock/movements";

        $this->postJson($url, ['type' => 'entree', 'product_id' => $p->id, 'quantity' => 3, 'lot_number' => 'OLD', 'expiry_date' => now()->subDay()->toDateString()], $h)->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        $this->postJson($url, ['type' => 'entree', 'product_id' => $p->id, 'quantity' => 4, 'lot_number' => 'SOON', 'expiry_date' => now()->addDays(30)->toDateString()], $h)->assertCreated();
        $this->postJson($url, ['type' => 'entree', 'product_id' => $p->id, 'quantity' => 4, 'lot_number' => 'LATER', 'expiry_date' => now()->addYears(2)->toDateString()], $h)->assertCreated();

        $this->getJson("/api/backoffice/officine/{$a->id}/stock/batches?status=expiring", $h)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.lot_number', 'SOON')->assertJsonPath('data.0.status', 'expiring');
        $this->getJson("/api/backoffice/officine/{$a->id}/dashboard", $h)->assertJsonPath('kpis.expiring', 1);

        $soon = ProductBatch::where('lot_number', 'SOON')->first();
        $this->postJson("/api/backoffice/officine/{$a->id}/stock/batches/{$soon->id}/withdraw", ['note' => 'Rappel de lot'], $h)->assertOk();
        $this->assertSame(4, $p->fresh()->stock);
        $this->assertNotNull($soon->fresh()->withdrawn_at);
    }

    /* ---------- Commandes (§11) ---------- */

    public function test_suivi_des_commandes_de_l_officine(): void
    {
        [$a, $p] = $this->shopWithProduct();
        [$b, $pb] = $this->shopWithProduct();
        $client = $this->client();
        $order = fn (array $items) => $this->actingAs($client, 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => $items], $this->pharmaHeaders())->assertCreated()->json('order.id');
        $own = $order([['product_id' => $p->id, 'quantity' => 3]]);
        $shared = $order([['product_id' => $p->id, 'quantity' => 1], ['product_id' => $pb->id, 'quantity' => 1]]);
        $this->assertSame(6, $p->fresh()->stock);

        $h = $this->as($this->member($a, 'preparateur'));
        $base = "/api/backoffice/officine/{$a->id}/orders";
        $this->getJson($base, $h)->assertOk()->assertJsonPath('total', 2);
        // La commande partagée ne montre que les articles de cette pharmacie.
        $this->getJson("{$base}/{$shared}", $h)->assertOk()->assertJsonCount(1, 'order.items');

        $this->patchJson("{$base}/{$own}/status", ['status' => 'delivered'], $h)->assertUnprocessable(); // pas d'étape sautée
        $this->patchJson("{$base}/{$own}/status", ['status' => 'confirmed'], $h)->assertOk();
        $this->patchJson("{$base}/{$own}/status", ['status' => 'cancelled'], $h)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("{$base}/{$own}/status", ['status' => 'cancelled', 'reason' => 'Client absent'], $h)->assertOk();
        $this->assertSame(9, $p->fresh()->stock); // 10 − 3 − 1 (commande partagée) + 3 rendus
        $this->assertSame('annulation', StockMovement::where('product_id', $p->id)->latest('id')->value('reason'));

        $this->patchJson("{$base}/{$shared}/status", ['status' => 'confirmed'], $h)->assertUnprocessable();
        // Commande d'une autre pharmacie, via cet espace : introuvable.
        $other = $order([['product_id' => $pb->id, 'quantity' => 1]]);
        $this->app['auth']->forgetGuards();
        $this->getJson("{$base}/{$other}", $h)->assertNotFound();
    }

    public function test_les_reservations_expirees_liberent_le_stock_automatiquement(): void
    {
        [$a, $p] = $this->shopWithProduct();
        $id = $this->actingAs($this->client(), 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $p->id, 'quantity' => 4]]], $this->pharmaHeaders())->json('order.id');
        $recent = $this->actingAs($this->client(), 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $p->id, 'quantity' => 1]]], $this->pharmaHeaders())->json('order.id');
        Order::whereKey($id)->update(['created_at' => now()->subHours(49)]);
        $this->assertSame(5, $p->fresh()->stock);

        $this->artisan('reservations:expire', ['--app' => 'pharmaconnect'])->assertSuccessful();

        $this->assertSame('cancelled', Order::find($id)->status);
        $this->assertSame('pending', Order::find($recent)->status);
        $this->assertSame(9, $p->fresh()->stock);
        $this->assertSame('expiration', StockMovement::where('product_id', $p->id)->latest('id')->value('reason'));
    }

    /* ---------- Équipe et multi-pharmacies (§3, §4) ---------- */

    public function test_le_titulaire_gere_son_equipe_mais_pas_le_role_de_titulaire(): void
    {
        [$a] = $this->shopWithProduct();
        [$b] = $this->shopWithProduct();
        $titulaire = $this->member($a, 'titulaire');
        $h = $this->as($titulaire);
        $roles = Role::where('scope', 'pharmacy')->pluck('id', 'slug');
        $team = "/api/backoffice/officine/{$a->id}/team";

        // Le titulaire n'enregistre pas de compte : c'est l'administration (module Personnel).
        $this->postJson($team, ['name' => 'Awa', 'email' => 'awa@officine.test', 'role_id' => $roles['caissier'], 'password' => 'Caisse12345'], $h)->assertForbidden();
        $admin = $this->as($this->platform('super_admin'));
        $memberId = $this->postJson($team, ['name' => 'Awa', 'email' => 'awa@officine.test', 'role_id' => $roles['caissier'], 'password' => 'Caisse12345'], $admin)->assertCreated()->json('member.id');
        // Un rôle MUZAYA ne peut pas être donné dans une officine.
        $this->postJson($team, ['name' => 'Y', 'email' => 'y@officine.test', 'role_id' => Role::where('slug', 'super_admin')->value('id'), 'password' => 'SuperAdmin123'], $admin)->assertUnprocessable();
        $h = $this->as($titulaire);
        $this->patchJson("{$team}/{$memberId}", ['role_id' => $roles['gestionnaire'], 'reason' => 'Promotion'], $h)->assertForbidden();
        $this->patchJson("{$team}/{$memberId}", ['active' => false, 'reason' => 'Fin de contrat'], $h)->assertOk();
        $own = StaffPharmacy::where('staff_user_id', $titulaire->id)->value('id');
        $this->patchJson("{$team}/{$own}", ['active' => false, 'reason' => 'test'], $h)->assertUnprocessable();

        // Employé désactivé : plus d'accès à l'officine.
        $awa = StaffUser::where('email', 'awa@officine.test')->first();
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/backoffice/login', ['email' => 'awa@officine.test', 'password' => 'Caisse12345'], $this->backofficeHeaders())->json('token');
        $this->getJson("/api/backoffice/officine/{$a->id}/orders", $this->backofficeHeaders($token))->assertForbidden();

        // Un même compte, plusieurs pharmacies : rattaché à B par l'administration.
        $hb = $this->as($this->platform('super_admin'));
        $this->postJson("/api/backoffice/officine/{$b->id}/team", ['name' => 'Awa', 'email' => 'AWA@officine.test', 'role_id' => $roles['gestionnaire']], $hb)->assertCreated()->assertJsonPath('message', 'Compte existant rattaché à la pharmacie.');
        $this->assertSame(1, StaffUser::where('email', 'awa@officine.test')->count());
        $this->assertSame([$b->id], collect($awa->fresh()->pharmaciesProfile())->pluck('id')->all()); // A désactivé
    }

    public function test_muzaya_nomme_le_titulaire_et_place_la_pharmacie_sur_la_carte(): void
    {
        [$a] = $this->shopWithProduct();
        $h = $this->as($this->platform('admin_general'));

        $this->postJson("/api/backoffice/pharmacies/{$a->id}/owner", ['name' => 'Dr Mbemba', 'email' => 'mbemba@officine.test', 'password' => 'Titulaire2026'], $h)->assertCreated();
        $this->getJson("/api/backoffice/pharmacies/{$a->id}", $h)->assertOk()->assertJsonPath('team.0.role.slug', 'titulaire');
        $this->patchJson("/api/backoffice/pharmacies/{$a->id}/location", ['latitude' => 48.8, 'longitude' => 2.3], $h)->assertUnprocessable();
        $this->patchJson("/api/backoffice/pharmacies/{$a->id}/location", ['latitude' => -4.27, 'longitude' => 15.28], $h)->assertOk()->assertJsonPath('pharmacy.latitude', -4.27);

        // Personnel : le titulaire figure parmi les employés d'officine, pas dans l'équipe MUZAYA.
        $super = $this->as($this->platform('super_admin'));
        $this->assertNotContains('mbemba@officine.test', collect($this->getJson('/api/backoffice/administrators?type=platform', $super)->json())->pluck('email')->all());
        $this->assertContains('mbemba@officine.test', collect($this->getJson('/api/backoffice/administrators?type=pharmacy', $super)->json())->pluck('email')->all());
        // Un rôle MUZAYA ne reçoit pas de permission d'officine.
        $this->postJson('/api/backoffice/roles', ['name' => 'Mélange', 'permissions' => ['users.view', 'officine.stock.manage']], $super)->assertUnprocessable();
        $this->postJson('/api/backoffice/roles', ['name' => 'Stagiaire', 'scope' => 'pharmacy', 'permissions' => ['officine.products.view']], $super)->assertCreated();
    }

    public function test_les_informations_de_l_officine(): void
    {
        [$a] = $this->shopWithProduct();
        $h = $this->as($this->member($a, 'titulaire'));

        $this->patchJson("/api/backoffice/officine/{$a->id}/settings", ['address' => '1 rue Malonga, Bacongo, Brazzaville', 'hours' => '8h-20h', 'latitude' => -4.286, 'longitude' => 15.261], $h)->assertOk()
            ->assertJsonPath('pharmacy.city', 'Brazzaville')->assertJsonPath('pharmacy.hours', '8h-20h');
        $this->patchJson("/api/backoffice/officine/{$a->id}/settings", ['phone' => '<script>'], $h)->assertUnprocessable();
        $this->assertSame(-4.286, $a->fresh()->latitude);
        $this->getJson("/api/backoffice/officine/{$a->id}/activity", $h)->assertOk()->assertJsonPath('data.0.action', 'officine.settings.updated');
    }
}
