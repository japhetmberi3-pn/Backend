<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Message;
use App\Models\Review;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Journal d'audit : qui, quand, sur quel élément, avant / après ;
 * jamais de données sensibles ; impossible à falsifier ; réservé à l'admin.
 */
class AuditLogTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function lastFor(string $type, int $id, string $event): AuditLog
    {
        return AuditLog::where('auditable_type', $type)->where('auditable_id', $id)->where('event', $event)->latest('id')->firstOrFail();
    }

    public function test_la_creation_d_un_produit_est_attribuee_a_son_auteur(): void
    {
        $seller = $this->seller(['name' => 'Pharmacie Centrale']);

        $id = $this->actingAs($seller, 'sanctum')->postJson('/api/products', [
            'name' => 'Doliprane 500',
            'description' => 'Paracétamol',
            'price' => 1500,
            'stock' => 40,
        ])->assertCreated()->json('product.id') ?? \App\Models\Product::latest('id')->value('id');

        $log = $this->lastFor('Product', $id, 'created');
        $this->assertSame($seller->id, $log->user_id);
        $this->assertSame('Pharmacie Centrale', $log->actor_name);
        $this->assertSame('vendeur', $log->actor_role);
        $this->assertStringContainsString('Doliprane 500', $log->auditable_label);
        $this->assertEquals(1500, $log->new_values['price']);
        $this->assertNull($log->old_values);
        $this->assertNotNull($log->created_at);
        $this->assertSame('POST /api/products', $log->url);
    }

    public function test_un_changement_de_statut_garde_l_avant_et_l_apres(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);
        $orderId = $this->orderAs($this->client(), [[$product, 1]]);

        $this->actingAs($seller, 'sanctum')->patchJson("/api/orders/{$orderId}/status", ['status' => 'confirmed'])->assertOk();

        $log = $this->lastFor('Order', $orderId, 'updated');
        $this->assertSame(['status' => 'pending'], $log->old_values);
        $this->assertSame(['status' => 'confirmed'], $log->new_values);
        $this->assertSame($seller->id, $log->user_id);
        $this->assertSame("Commande #{$orderId}", $log->auditable_label);
    }

    public function test_une_suppression_garde_les_dernieres_valeurs_et_l_auteur(): void
    {
        $review = Review::create(['user_id' => $this->client()->id, 'product_id' => $this->productOf($this->seller())->id, 'rating' => 1, 'comment' => 'Nul']);
        $admin = $this->admin(['name' => 'Modératrice']);

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/reviews/{$review->id}")->assertOk();

        $log = $this->lastFor('Review', $review->id, 'deleted');
        $this->assertSame('Modératrice', $log->actor_name);
        $this->assertSame(1, $log->old_values['rating']);
        $this->assertSame('Nul', $log->old_values['comment']);
        $this->assertNull($log->new_values);
    }

    public function test_l_inscription_est_attribuee_au_nouveau_compte_sans_mot_de_passe(): void
    {
        $id = $this->postJson('/api/register', ['name' => 'Awa', 'email' => 'awa@example.com', 'password' => 'MotDePasseSecret42'])
            ->assertCreated()->json('user.id');

        $log = $this->lastFor('User', $id, 'created');
        $this->assertSame($id, $log->user_id);
        $this->assertArrayNotHasKey('password', $log->new_values);
        $this->assertStringNotContainsString('MotDePasseSecret42', json_encode($log->getAttributes()));
    }

    public function test_les_champs_sensibles_ou_techniques_ne_creent_pas_d_entree(): void
    {
        $user = $this->client();
        $before = AuditLog::count();

        // Changement de mot de passe seul, puis activité (last_seen_at) : rien d'auditable.
        $user->update(['password' => 'nouveaumdp123']);
        $this->actingAs($user, 'sanctum')->getJson('/api/notifications')->assertOk();
        $user->forceFill(['last_seen_at' => now()])->save();

        $this->assertSame($before, AuditLog::count());
    }

    public function test_le_contenu_des_messages_n_est_jamais_copie(): void
    {
        $client = $this->client();
        $conversation = $this->actingAs($client, 'sanctum')
            ->postJson('/api/conversations', ['participant_id' => $this->admin()->id])
            ->assertSuccessful()->json('conversation.id');

        $this->actingAs($client, 'sanctum')
            ->postJson("/api/conversations/{$conversation}/messages", ['message' => 'Mon ordonnance confidentielle'])
            ->assertSuccessful();

        $message = Message::latest('id')->firstOrFail();
        $log = $this->lastFor('Message', $message->id, 'created');
        $this->assertArrayNotHasKey('message', $log->new_values);
        $this->assertStringNotContainsString('confidentielle', json_encode($log->getAttributes()));
    }

    public function test_une_promotion_admin_en_console_est_tracee(): void
    {
        $user = $this->client(['email' => 'promu@example.com']);

        $this->artisan('user:admin', ['email' => 'promu@example.com'])->assertSuccessful();

        $log = $this->lastFor('User', $user->id, 'updated');
        $this->assertSame(['role' => 'client'], $log->old_values);
        $this->assertSame(['role' => 'admin'], $log->new_values);
    }

    public function test_le_journal_ne_peut_pas_etre_modifie_ni_supprime(): void
    {
        $this->client();
        $log = AuditLog::firstOrFail();

        try {
            $log->update(['actor_name' => 'Quelqu’un d’autre']);
            $this->fail('La modification aurait dû être refusée.');
        } catch (LogicException) {
        }

        try {
            $log->delete();
            $this->fail('La suppression aurait dû être refusée.');
        } catch (LogicException) {
        }

        $this->assertNotSame('Quelqu’un d’autre', $log->fresh()->actor_name);
    }

    public function test_seul_un_admin_consulte_et_exporte_l_audit(): void
    {
        $this->getJson('/api/admin/audit')->assertUnauthorized();
        $this->actingAs($this->client(), 'sanctum')->getJson('/api/admin/audit')->assertForbidden();
        $this->actingAs($this->seller(), 'sanctum')->getJson('/api/admin/audit')->assertForbidden();
        $this->actingAs($this->seller(), 'sanctum')->get('/api/admin/audit/export')->assertForbidden();

        $this->actingAs($this->admin(), 'sanctum')->getJson('/api/admin/audit')
            ->assertOk()
            ->assertJsonStructure(['stats' => ['total', 'today', 'actors_today', 'deleted', 'types'], 'logs' => ['data', 'total']]);
    }

    public function test_historique_d_un_element_et_filtres(): void
    {
        $seller = $this->seller();
        $product = $this->productOf($seller);
        $product->update(['price' => 999]);
        $product->update(['stock' => 3]);
        $admin = $this->admin();

        $history = $this->actingAs($admin, 'sanctum')->getJson("/api/admin/audit?type=Product&id={$product->id}")->assertOk()->json('logs.data');

        $this->assertSame(['updated', 'updated', 'created'], array_column($history, 'event'));
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/audit?event=deleted')->assertJsonPath('logs.total', 0);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/audit?type=' . urlencode("Product' OR 1=1"))->assertUnprocessable();
    }

    public function test_l_export_csv_neutralise_les_formules_excel(): void
    {
        $this->client(['name' => '=HYPERLINK("http://pirate.test","clic")']);

        $csv = $this->actingAs($this->admin(), 'sanctum')->get('/api/admin/audit/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('Date;Auteur;E-mail', $csv);
        $this->assertStringNotContainsString(';=HYPERLINK', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        // L'export lui-même laisse une trace.
        $this->assertDatabaseHas('activity_logs', ['action' => 'admin.audit_export']);
    }

    public function test_l_audit_de_pharmaconnect_reste_dans_sa_base(): void
    {
        $this->postJson('/api/register', ['name' => 'P', 'email' => 'p@example.com', 'password' => 'motdepasse123'], $this->pharmaHeaders())->assertCreated();

        $this->assertSame(1, DB::connection('pharma')->table('audit_logs')->where('actor_email', 'p@example.com')->count());
        $this->assertSame(0, DB::connection('mysql')->table('audit_logs')->where('actor_email', 'p@example.com')->count());
    }
}
