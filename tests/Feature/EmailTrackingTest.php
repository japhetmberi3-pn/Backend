<?php

namespace Tests\Feature;

use App\Mail\OrderPlacedMail;
use App\Models\EmailLog;
use App\Models\Order;
use App\Services\OrderMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\TestCase;

class EmailTrackingTest extends TestCase
{
    use RefreshDatabase, CreatesShopData;

    public function test_chaque_mail_envoye_est_enregistre_comme_envoye(): void
    {
        Mail::fake();

        $admin = $this->admin();
        $seller = $this->seller();
        $client = $this->client();

        $orderId = $this->orderAs($client, [[$this->productOf($seller), 1]]);

        $this->assertSame(3, EmailLog::where('order_id', $orderId)->count());

        foreach ([[$client, 'client'], [$admin, 'admin'], [$seller, 'vendeur']] as [$user, $audience]) {
            $log = EmailLog::where('user_id', $user->id)->firstOrFail();

            $this->assertSame(EmailLog::SENT, $log->status);
            $this->assertSame($audience, $log->audience);
            $this->assertSame($user->email, $log->email);
            $this->assertNotNull($log->sent_at);
            $this->assertNull($log->opened_at);
        }
    }

    public function test_un_echec_d_envoi_est_enregistre_comme_non_envoye_puis_rattrape(): void
    {
        $client = $this->client();
        $product = $this->productOf($this->seller());

        // Gmail indisponible : transport Gmail sans compte connecté.
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['mail.default' => 'gmail', 'mail.mailers.gmail' => ['transport' => 'gmail']]);

        $orderId = $this->orderAs($client, [[$product, 1]]);

        $log = EmailLog::where('order_id', $orderId)->where('user_id', $client->id)->firstOrFail();
        $this->assertSame(EmailLog::PENDING, $log->status);
        $this->assertSame(1, $log->attempts);
        $this->assertNull($log->sent_at);

        // Gmail revient : le renvoi automatique passe le mail en « envoyé ».
        config(['mail.default' => 'array']);
        app('mail.manager')->forgetMailers();
        app(OrderMailer::class)->retryPending();

        $log->refresh();
        $this->assertSame(EmailLog::SENT, $log->status);
        $this->assertSame(2, $log->attempts);
        $this->assertNotNull($log->sent_at);
    }

    public function test_le_mail_contient_le_pixel_de_suivi(): void
    {
        Mail::fake();

        $client = $this->client();
        $orderId = $this->orderAs($client, [[$this->productOf($this->seller()), 1]]);
        $log = EmailLog::where('user_id', $client->id)->firstOrFail();

        $html = (new OrderPlacedMail(Order::find($orderId), $client, 'client', $log->trackingUrl()))->render();

        $this->assertStringContainsString(
            '<img src="' . $log->trackingUrl() . '"',
            $html
        );
    }

    public function test_ouvrir_le_mail_enregistre_l_ouverture(): void
    {
        Mail::fake();

        $client = $this->client();
        $this->orderAs($client, [[$this->productOf($this->seller()), 1]]);
        $log = EmailLog::where('user_id', $client->id)->firstOrFail();

        $this->get($log->trackingUrl())
            ->assertOk()
            ->assertHeader('Content-Type', 'image/gif');

        $this->travel(1)->hours();
        $this->get($log->trackingUrl())->assertOk();

        $log->refresh();
        $this->assertNotNull($log->opened_at);
        $this->assertSame(2, $log->open_count);
        $this->assertTrue($log->last_opened_at->gt($log->opened_at));
    }

    public function test_un_jeton_inconnu_renvoie_le_pixel_sans_rien_enregistrer(): void
    {
        $this->get('/api/emails/' . str_repeat('a', 48) . '/open.gif')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/gif');

        $this->assertDatabaseCount('email_logs', 0);
    }

    public function test_l_admin_voit_les_stats_et_peut_filtrer(): void
    {
        Mail::fake();

        $admin = $this->admin();
        $seller = $this->seller();
        $opener = $this->client(['email' => 'lecteur@example.com']);
        $other = $this->client(['email' => 'distrait@example.com']);

        $this->orderAs($opener, [[$this->productOf($seller), 1]]);
        $this->orderAs($other, [[$this->productOf($seller), 1]]);

        // Le premier client ouvre son mail.
        $this->get(EmailLog::where('user_id', $opener->id)->first()->trackingUrl());

        // Un mail resté en attente.
        EmailLog::where('user_id', $other->id)->update(['status' => EmailLog::PENDING, 'sent_at' => null]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/emails')
            ->assertOk();

        // 2 commandes × 3 destinataires (client, admin, vendeur)
        $response->assertJsonPath('stats.total', 6)
            ->assertJsonPath('stats.sent', 5)
            ->assertJsonPath('stats.not_sent', 1)
            ->assertJsonPath('stats.opened', 1)
            ->assertJsonPath('stats.not_opened', 4);

        // Le jeton du pixel ne doit jamais sortir.
        $this->assertArrayNotHasKey('tracking_token', $response->json('emails.data.0'));

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/emails?opened=1')
            ->assertJsonPath('emails.total', 1)
            ->assertJsonPath('emails.data.0.email', 'lecteur@example.com');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/emails?status=pending')
            ->assertJsonPath('emails.total', 1)
            ->assertJsonPath('emails.data.0.email', 'distrait@example.com');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/emails?opened=0&audience=client')
            ->assertJsonPath('emails.total', 0);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/emails?q=lecteur')
            ->assertJsonPath('emails.total', 1);
    }

    public function test_seul_l_admin_voit_le_suivi_des_mails(): void
    {
        $this->actingAs($this->seller(), 'sanctum')->getJson('/api/admin/emails')->assertForbidden();
        $this->actingAs($this->client(), 'sanctum')->getJson('/api/admin/emails')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/emails')->assertUnauthorized();
    }
}
