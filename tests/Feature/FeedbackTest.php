<?php

namespace Tests\Feature;

use App\Models\Feedback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\CreatesShopData;
use Tests\TestCase;

/**
 * Retours sur la plateforme : envoi (visiteur / connecté), historique, traitement admin.
 */
class FeedbackTest extends TestCase
{
    use RefreshDatabase, CreatesShopData;

    private function send(array $data = [], array $headers = [])
    {
        return $this->postJson('/api/feedback', $data + [
            'type' => 'suggestion',
            'rating' => 4,
            'message' => 'Ajoutez la livraison le dimanche.',
        ], $headers);
    }

    public function test_un_visiteur_doit_donner_son_nom_et_son_email(): void
    {
        $this->send()->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);

        $this->send(['name' => 'Awa', 'email' => 'awa@example.com'])->assertCreated();

        $this->assertDatabaseHas('feedback', ['name' => 'Awa', 'email' => 'awa@example.com', 'user_id' => null, 'status' => 'new']);
    }

    public function test_un_utilisateur_connecte_ne_peut_pas_se_faire_passer_pour_un_autre(): void
    {
        $user = $this->client(['name' => 'Vrai Nom', 'email' => 'vrai@example.com']);
        $token = $user->createToken('t')->plainTextToken;

        $this->send(['name' => 'Usurpateur', 'email' => 'autre@example.com'], ['Authorization' => "Bearer {$token}"])->assertCreated();

        $this->assertDatabaseHas('feedback', ['user_id' => $user->id, 'name' => 'Vrai Nom', 'email' => 'vrai@example.com']);
    }

    public function test_on_ne_peut_pas_s_attribuer_un_statut_ou_une_reponse_a_l_envoi(): void
    {
        $this->send([
            'name' => 'Awa',
            'email' => 'awa@example.com',
            'status' => 'resolved',
            'admin_reply' => 'Fausse réponse',
            'user_id' => 999,
        ])->assertCreated();

        $feedback = Feedback::sole();
        $this->assertSame('new', $feedback->status);
        $this->assertNull($feedback->admin_reply);
        $this->assertNull($feedback->user_id);
    }

    public function test_validation_du_type_de_la_note_et_du_message(): void
    {
        $visitor = ['name' => 'Awa', 'email' => 'awa@example.com'];

        $this->send($visitor + ['type' => 'piratage'])->assertJsonValidationErrors('type');
        $this->send($visitor + ['rating' => 9])->assertJsonValidationErrors('rating');
        $this->send($visitor + ['message' => 'ok'])->assertJsonValidationErrors('message');
        $this->send($visitor + ['message' => str_repeat('a', 2001)])->assertJsonValidationErrors('message');
    }

    public function test_l_envoi_est_limite_contre_le_spam(): void
    {
        $visitor = ['name' => 'Awa', 'email' => 'awa@example.com'];

        for ($i = 0; $i < 5; $i++) {
            $this->send($visitor)->assertCreated();
        }

        $this->send($visitor)->assertStatus(429);
    }

    public function test_mes_retours_ne_montre_que_les_miens(): void
    {
        $me = $this->client();
        $other = $this->client();
        Feedback::create(['user_id' => $me->id, 'type' => 'bug', 'message' => 'Le mien', 'status' => 'new']);
        Feedback::create(['user_id' => $other->id, 'type' => 'bug', 'message' => 'Pas le mien', 'status' => 'new']);

        $this->actingAs($me, 'sanctum')->getJson('/api/feedback/mine')->assertOk()->assertJsonCount(1)->assertJsonPath('0.message', 'Le mien');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/feedback/mine')->assertUnauthorized();
    }

    public function test_seul_un_admin_liste_et_traite_les_retours(): void
    {
        $feedback = Feedback::create(['type' => 'plainte', 'message' => 'Commande en retard', 'status' => 'new', 'name' => 'A', 'email' => 'a@example.com']);

        foreach ([$this->client(), $this->seller()] as $notAdmin) {
            $this->actingAs($notAdmin, 'sanctum')->getJson('/api/admin/feedback')->assertForbidden();
            $this->actingAs($notAdmin, 'sanctum')->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'resolved'])->assertForbidden();
        }
        $this->assertSame('new', $feedback->fresh()->status);

        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/feedback')->assertOk()->assertJsonPath('stats.new', 1);

        // Répondre fait passer « nouveau » à « en cours ».
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/feedback/{$feedback->id}", ['admin_reply' => 'Nous regardons.'])
            ->assertOk()
            ->assertJsonPath('status', 'in_progress');
        $this->assertNotNull($feedback->fresh()->replied_at);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'resolved'])->assertJsonPath('status', 'resolved');
        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'supprime'])->assertUnprocessable();
    }
}
