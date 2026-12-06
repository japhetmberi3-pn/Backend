<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\CreatesShopData;
use Tests\TestCase;

/**
 * Journal d'activité : ce qui est enregistré (et ce qui ne doit jamais l'être),
 * et qui peut le consulter.
 */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase, CreatesShopData;

    public function test_un_echec_de_connexion_est_journalise_sans_le_mot_de_passe(): void
    {
        $this->client(['email' => 'cible@example.com']);

        $this->postJson('/api/login', ['email' => 'cible@example.com', 'password' => 'MotDePasseSecret42'])->assertStatus(422);

        $log = ActivityLog::sole();
        $this->assertSame('warning', $log->level);
        $this->assertSame('auth.login', $log->action);
        $this->assertSame('cible@example.com', $log->meta['email']);
        $this->assertNull($log->user_id);
        $this->assertStringNotContainsString('MotDePasseSecret42', json_encode($log->toArray()));
    }

    public function test_une_connexion_reussie_est_rattachee_a_l_utilisateur(): void
    {
        $user = $this->client(['email' => 'ok@example.com', 'password' => 'motdepasse123']);

        $this->postJson('/api/login', ['email' => 'ok@example.com', 'password' => 'motdepasse123'])->assertOk();

        $log = ActivityLog::sole();
        $this->assertSame('info', $log->level);
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame(200, $log->status);
    }

    public function test_les_lectures_ne_sont_pas_journalisees_mais_les_refus_si(): void
    {
        $client = $this->client();

        $this->actingAs($client, 'sanctum')->getJson('/api/notifications')->assertOk();
        $this->assertSame(0, ActivityLog::count());

        $this->actingAs($client, 'sanctum')->getJson('/api/admin/logs')->assertForbidden();
        $this->assertSame('warning', ActivityLog::sole()->level);
    }

    public function test_les_lectures_de_notifications_ne_polluent_pas_le_journal(): void
    {
        $this->actingAs($this->client(), 'sanctum')->patchJson('/api/notifications/read-all');

        $this->assertSame(0, ActivityLog::count());
    }

    public function test_seul_un_admin_consulte_le_journal(): void
    {
        $this->getJson('/api/admin/logs')->assertUnauthorized();
        $this->actingAs($this->client(), 'sanctum')->getJson('/api/admin/logs')->assertForbidden();
        $this->actingAs($this->seller(), 'sanctum')->getJson('/api/admin/logs')->assertForbidden();

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/logs')
            ->assertOk()
            ->assertJsonStructure(['stats' => ['total', 'today', 'logins_today', 'warnings', 'errors', 'by_category'], 'logs' => ['data', 'total']]);
    }

    public function test_les_filtres_du_journal(): void
    {
        ActivityLog::record('auth.login', 'Connexion', ['level' => 'info']);
        ActivityLog::record('commande.create', 'Commande passée', ['level' => 'info']);
        ActivityLog::record('auth.login', 'Échec de connexion', ['level' => 'warning']);

        $admin = $this->admin();
        $get = fn (string $q) => $this->actingAs($admin, 'sanctum')->getJson("/api/admin/logs?{$q}")->assertOk()->json('logs.data');

        $this->assertCount(1, $get('level=warning'));
        $this->assertCount(1, $get('category=commande'));
        $this->assertCount(1, $get('q=Commande'));
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/logs?level=nimporte')->assertUnprocessable();
    }

    public function test_un_texte_de_recherche_avec_caracteres_sql_ne_casse_rien(): void
    {
        ActivityLog::record('auth.login', 'Connexion', ['level' => 'info']);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/admin/logs?q=' . urlencode("' OR 1=1 --"))
            ->assertOk()
            ->assertJsonPath('logs.total', 0);
    }
}
