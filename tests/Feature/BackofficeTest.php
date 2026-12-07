<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffLoginLog;
use App\Models\Backoffice\StaffUser;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Support\AppContext;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Back-office PharmaConnect : base séparée pour l'équipe, données PharmaConnect administrées.
 */
class BackofficeTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function staff(string $role = 'super_admin', array $attrs = []): StaffUser
    {
        return StaffUser::create($attrs + [
            'name' => 'Agent ' . $role,
            'email' => $role . uniqid() . '@muzaya.test',
            'password' => 'MotDePasse123',
            'role_id' => Role::where('slug', $role)->value('id'),
        ]);
    }

    private function login(StaffUser $staff, string $password = 'MotDePasse123'): string
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => $password], $this->backofficeHeaders())
            ->assertOk()->json('token');
    }

    private function as(StaffUser $staff): array
    {
        return $this->backofficeHeaders($this->login($staff));
    }

    public function test_connexion_profil_permissions_et_historique(): void
    {
        $staff = $this->staff('finance');
        $res = $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk();

        $this->assertNotNull($res->json('expires_at'));
        $this->assertSame('finance', $res->json('user.role.slug'));
        $this->assertContains('finance.view', $res->json('user.permissions'));
        $this->assertNotContains('pharmacies.validate', $res->json('user.permissions'));

        // Le jeton est stocké dans la base du back-office, pas dans celle de PharmaConnect.
        $this->assertDatabaseCount('personal_access_tokens', 1, 'backoffice');
        $this->assertDatabaseCount('personal_access_tokens', 0, 'pharma');
        $this->assertTrue(StaffLoginLog::where('staff_user_id', $staff->id)->where('success', true)->exists());
    }

    public function test_les_tentatives_sont_limitees_et_journalisees(): void
    {
        $staff = $this->staff();
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'mauvais'], $this->backofficeHeaders())->assertStatus(422);
        }
        $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertStatus(429);
        $this->assertSame(5, StaffLoginLog::where('email', $staff->email)->where('success', false)->where('reason', 'identifiants incorrects')->count());
    }

    public function test_un_jeton_pharmaconnect_ne_donne_pas_acces_au_back_office(): void
    {
        AppContext::use(AppContext::PHARMA);
        $admin = $this->admin();
        $pharmaToken = $admin->createToken('x')->plainTextToken;
        AppContext::use(AppContext::SHOPX);

        $this->getJson('/api/backoffice/me', $this->backofficeHeaders($pharmaToken))->assertUnauthorized();

        // Et un jeton du back-office n'ouvre rien côté PharmaConnect.
        $this->app['auth']->forgetGuards();
        $staffToken = $this->login($this->staff());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/user', $this->pharmaHeaders($staffToken))->assertUnauthorized();
    }

    public function test_les_routes_ne_repondent_qu_avec_l_en_tete_du_back_office(): void
    {
        $this->postJson('/api/backoffice/login', ['email' => 'x@y.z', 'password' => 'abc'], $this->pharmaHeaders())->assertNotFound();
    }

    public function test_un_role_n_accede_qu_a_ses_modules(): void
    {
        $support = $this->as($this->staff('support'));

        $this->getJson('/api/backoffice/users', $support)->assertOk();
        $this->getJson('/api/backoffice/dashboard', $support)->assertForbidden();
        $this->getJson('/api/backoffice/administrators', $support)->assertForbidden();
        // Pharmacie réelle : le refus doit venir des permissions, pas d'une 404.
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $this->postJson("/api/backoffice/pharmacies/{$shop->id}/suspend", ['reason' => 'test test'], $support)->assertForbidden();
    }

    public function test_validation_d_une_pharmacie_avec_motif_et_journal(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $shop->forceFill(['verification_status' => 'pending'])->save();
        $headers = $this->as($this->staff('admin_general'));

        $this->postJson("/api/backoffice/pharmacies/{$shop->id}/verify", ['decision' => 'rejected'], $headers)->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/backoffice/pharmacies/{$shop->id}/verify", ['decision' => 'documents_requested', 'note' => 'Autorisation d’exercer'], $headers)->assertOk();
        $this->postJson("/api/backoffice/pharmacies/{$shop->id}/verify", ['decision' => 'verified'], $headers)->assertOk()
            ->assertJsonPath('pharmacy.verification_status', 'verified');

        $this->assertSame(['pharmacy.documents_requested', 'pharmacy.verified'], StaffAuditLog::orderBy('id')->pluck('action')->all());
        $this->assertSame('Autorisation d’exercer', StaffAuditLog::first()->reason);

        $dossier = $this->getJson("/api/backoffice/pharmacies/{$shop->id}", $headers)->assertOk();
        $this->assertCount(2, collect($dossier->json('history'))->where('source', 'back-office'));
    }

    public function test_suspendre_une_pharmacie_masque_ses_produits(): void
    {
        AppContext::use(AppContext::PHARMA);
        $product = $this->productOf($this->seller(), ['name' => 'Doliprane']);
        $headers = $this->as($this->staff());

        $this->postJson("/api/backoffice/pharmacies/{$product->shop_id}/suspend", ['reason' => 'Autorisation expirée'], $headers)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/products/browse', $this->pharmaHeaders())->assertJsonPath('total', 0);
        $this->getJson("/api/products/{$product->id}", $this->pharmaHeaders())->assertNotFound();
    }

    public function test_suspendre_un_utilisateur_le_deconnecte_et_bloque_la_connexion(): void
    {
        AppContext::use(AppContext::PHARMA);
        $client = $this->client(['password' => 'secret123']);
        $client->createToken('x');
        $headers = $this->as($this->staff());

        $this->postJson("/api/backoffice/users/{$client->id}/suspend", ['reason' => 'Non'], $headers)->assertUnprocessable();
        $this->postJson("/api/backoffice/users/{$client->id}/suspend", ['reason' => 'Fraude au paiement'], $headers)->assertOk();
        $this->assertSame(0, $client->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => $client->email, 'password' => 'secret123'], $this->pharmaHeaders())->assertForbidden();
    }

    public function test_annuler_une_reservation_libere_le_stock_et_garde_la_trace(): void
    {
        AppContext::use(AppContext::PHARMA);
        $client = $this->client();
        $product = $this->productOf($this->seller(), ['stock' => 10]);
        $orderId = $this->actingAs($client, 'sanctum')->postJson('/api/orders', [
            'order_type' => 'purchase', 'payment_method' => 'cash_on_delivery',
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
        ], $this->pharmaHeaders())->assertCreated()->json('order.id');
        $this->assertSame(6, $product->fresh()->stock);
        $this->app['auth']->forgetGuards();

        $headers = $this->as($this->staff('admin_general'));
        $this->getJson('/api/backoffice/reservations', $headers)->assertOk()->assertJsonPath('total', 1);

        $this->patchJson("/api/backoffice/reservations/{$orderId}/status", ['status' => 'cancelled', 'reason' => 'Client injoignable'], $headers)->assertOk();
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame('cancelled', Order::find($orderId)->status);

        // Commande annulée : plus modifiable.
        $this->patchJson("/api/backoffice/orders/{$orderId}/status", ['status' => 'confirmed', 'reason' => 'Réouverture'], $headers)->assertUnprocessable();

        // Journal PharmaConnect : l'auteur est le membre du back-office, pas un utilisateur du site.
        $audit = \App\Models\AuditLog::where('auditable_type', 'Order')->where('auditable_id', $orderId)->latest('id')->first();
        $this->assertNull($audit->user_id);
        $this->assertStringContainsString('(back-office)', $audit->actor_name);
    }

    public function test_catalogue_doublons_fiches_incompletes_et_correction_de_stock_justifiee(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $a = $this->productOf($seller, ['name' => 'Doliprane']);
        $this->productOf($seller, ['name' => ' doliprane ']);
        $this->productOf($seller, ['name' => 'Amoxicilline', 'dci' => 'Amoxicilline', 'dosage' => '500 mg', 'form' => 'Gélule', 'laboratory' => 'Sandoz']);
        $headers = $this->as($this->staff());

        $this->assertSame(2, $this->getJson('/api/backoffice/products?check=duplicates', $headers)->json('total'));
        $this->assertSame(2, $this->getJson('/api/backoffice/products?check=incomplete', $headers)->json('total'));

        $this->patchJson("/api/backoffice/products/{$a->id}", ['stock' => 3], $headers)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/api/backoffice/products/{$a->id}", ['stock' => 3, 'reason' => 'Inventaire physique', 'dci' => 'Paracétamol'], $headers)->assertOk();
        $this->assertSame('product.stock_corrected', StaffAuditLog::latest('id')->value('action'));

        $this->postJson("/api/backoffice/products/{$a->id}/archive", ['archived' => true, 'reason' => 'Doublon'], $headers)->assertOk();
        $this->assertNotNull(Product::find($a->id)->archived_at);
    }

    public function test_gestion_des_administrateurs_et_du_dernier_super_admin(): void
    {
        $me = $this->staff();
        $headers = $this->as($me);
        $supportRole = Role::where('slug', 'support')->value('id');

        $id = $this->postJson('/api/backoffice/administrators', ['name' => 'Awa', 'email' => 'awa@muzaya.test', 'role_id' => $supportRole, 'password' => 'Provisoire2026'], $headers)
            ->assertCreated()->json('admin.id');

        $this->patchJson("/api/backoffice/administrators/{$me->id}", ['active' => false, 'reason' => 'test'], $headers)->assertUnprocessable();
        $this->patchJson("/api/backoffice/administrators/{$id}", ['active' => false, 'reason' => 'Départ'], $headers)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/backoffice/login', ['email' => 'awa@muzaya.test', 'password' => 'Provisoire2026'], $this->backofficeHeaders())->assertForbidden();
    }

    public function test_le_journal_du_back_office_est_inalterable(): void
    {
        $log = StaffAuditLog::create(['action' => 'test']);

        $this->expectException(\LogicException::class);
        $log->update(['action' => 'modifié']);
    }

    public function test_tableau_de_bord(): void
    {
        AppContext::use(AppContext::PHARMA);
        $this->client();
        $this->seller();
        $res = $this->getJson('/api/backoffice/dashboard', $this->as($this->staff()))->assertOk();

        $this->assertSame(1, $res->json('kpis.clients'));
        $this->assertSame(1, $res->json('kpis.pharmacies'));
        $this->assertCount(12, $res->json('charts.months'));
    }
}
