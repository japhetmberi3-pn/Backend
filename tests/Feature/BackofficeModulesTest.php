<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Content;
use App\Models\Order;
use App\Models\SupportTicket;
use App\Support\AppContext;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Modules Support, Notifications, Contenus, Rapports et Paramètres du back-office. */
class BackofficeModulesTest extends PharmaTestCase
{
    use CreatesShopData;

    private function as(string $role, ?int $shopId = null): array
    {
        $staff = StaffUser::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.cg', 'password' => 'MotDePasse123', 'role_id' => $shopId ? null : Role::where('slug', $role)->value('id')]);
        if ($shopId) {
            StaffPharmacy::create(['staff_user_id' => $staff->id, 'shop_id' => $shopId, 'role_id' => Role::where('slug', $role)->value('id')]);
        }
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    /* ---------- Support ---------- */

    public function test_support_de_l_officine_au_support_muzaya_avec_notes_internes(): void
    {
        AppContext::use(AppContext::PHARMA);
        $a = $this->seller()->shop;
        $b = $this->seller()->shop;
        $officine = $this->as('caissier', $a->id);

        $id = $this->postJson("/api/backoffice/officine/{$a->id}/support", ['subject' => 'Imprimante de reçus', 'category' => 'technique', 'message' => 'Le reçu ne s’imprime plus depuis ce matin.'], $officine)
            ->assertCreated()->json('ticket.id');
        $this->postJson("/api/backoffice/officine/{$a->id}/support", ['subject' => 'Urgent', 'category' => 'technique', 'priority' => 'urgente', 'message' => 'Priorité réservée à MUZAYA.'], $officine)->assertUnprocessable();

        $support = $this->as('support');
        $this->getJson('/api/backoffice/support?status=pending', $support)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.source', 'officine');
        $this->postJson("/api/backoffice/support/{$id}/reply", ['body' => 'Client difficile, à surveiller', 'internal' => true], $support)->assertOk();
        $this->postJson("/api/backoffice/support/{$id}/reply", ['body' => 'Redémarrez l’imprimante puis réessayez.'], $support)->assertOk();
        $this->assertSame('waiting', SupportTicket::find($id)->status);
        $this->assertSame('Support', SupportTicket::find($id)->assigned_name);

        // L'officine voit la réponse, pas la note interne ; l'autre pharmacie ne voit rien.
        $this->app['auth']->forgetGuards();
        $thread = $this->getJson("/api/backoffice/officine/{$a->id}/support/{$id}", $officine)->assertOk()->json('ticket.messages');
        $this->assertSame(['Le reçu ne s’imprime plus depuis ce matin.', 'Redémarrez l’imprimante puis réessayez.'], array_column($thread, 'body'));
        $this->getJson("/api/backoffice/officine/{$b->id}/support/{$id}", $officine)->assertForbidden();
        $this->postJson("/api/backoffice/officine/{$a->id}/support/{$id}/reply", ['body' => 'Ça marche, merci !'], $officine)->assertOk();
        $this->assertSame('open', SupportTicket::find($id)->status);

        $this->patchJson("/api/backoffice/support/{$id}", ['status' => 'closed', 'priority' => 'haute'], $this->as('support'))->assertOk();
        $this->postJson("/api/backoffice/officine/{$a->id}/support/{$id}/reply", ['body' => 'Encore une question'], $this->as('caissier', $a->id))->assertUnprocessable();
    }

    public function test_support_cote_site_et_notification_de_reponse(): void
    {
        AppContext::use(AppContext::PHARMA);
        $client = $this->client();
        $other = $this->client();
        $h = $this->pharmaHeaders();

        $id = $this->actingAs($client, 'sanctum')->postJson('/api/support/tickets', ['subject' => 'Réservation bloquée', 'category' => 'commande', 'message' => 'Ma réservation reste en attente depuis hier.'], $h)->assertCreated()->json('ticket.id');
        $this->actingAs($other, 'sanctum')->getJson("/api/support/tickets/{$id}", $h)->assertNotFound();

        $this->postJson("/api/backoffice/support/{$id}/reply", ['body' => 'La pharmacie a été relancée.'], $this->as('admin_general'))->assertOk();
        $this->assertSame('support', $client->notifications()->first()->data['type']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum')->getJson('/api/support/tickets', $h)->assertOk()->assertJsonPath('tickets.0.status', 'waiting');
        // Les droits : le rôle Finance ne voit pas le support.
        $this->getJson('/api/backoffice/support', $this->as('finance'))->assertForbidden();
    }

    /* ---------- Notifications (annonces) ---------- */

    public function test_annonces_par_audience(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 1]);
        $certified = $this->seller();
        $this->productOf($certified);
        $plain = $this->seller();
        $client = $this->client();
        $suspended = $this->client();
        $suspended->forceFill(['suspended_at' => now()])->save();
        $h = $this->as('commercial');

        $this->postJson('/api/backoffice/broadcasts/preview', ['audience' => 'certified'], $h)->assertOk()->assertJsonPath('recipients', 1);
        $this->postJson('/api/backoffice/broadcasts/preview', ['audience' => 'clients'], $h)->assertJsonPath('recipients', 1); // le suspendu est exclu
        $this->postJson('/api/backoffice/broadcasts/preview', ['audience' => 'pharmacy'], $h)->assertUnprocessable();

        Mail::fake();
        $this->postJson('/api/backoffice/broadcasts', ['title' => 'Nouveauté', 'message' => 'Le back-office des officines est disponible.', 'audience' => 'pharmacies', 'email' => true], $h)
            ->assertCreated()->assertJsonPath('broadcast.recipients', 2)->assertJsonPath('broadcast.emails_sent', 2);
        $this->assertSame('announcement', $plain->notifications()->first()->data['type']);
        $this->assertSame(0, $client->notifications()->count());
        $this->getJson('/api/backoffice/broadcasts', $h)->assertJsonPath('total', 1);
        $this->postJson('/api/backoffice/broadcasts', ['title' => 'X', 'message' => 'Test', 'audience' => 'clients'], $this->as('support'))->assertForbidden();
    }

    /* ---------- Contenus ---------- */

    public function test_contenus_publies_seulement(): void
    {
        AppContext::use(AppContext::PHARMA);
        $h = $this->as('admin_general');

        $draft = $this->postJson('/api/backoffice/contents', ['type' => 'page', 'title' => 'Conditions générales', 'body' => 'Texte des CGU'], $h)->assertCreated()->json('content');
        $this->assertSame('conditions-generales', $draft['slug']);
        $this->postJson('/api/backoffice/contents', ['type' => 'page', 'title' => 'Conditions générales'], $h)->assertCreated()->assertJsonPath('content.slug', 'conditions-generales-2');
        $this->postJson('/api/backoffice/contents', ['type' => 'faq', 'title' => 'Comment réserver ?', 'body' => 'Cliquez sur Réserver.', 'published' => true], $h)->assertCreated();
        $this->postJson('/api/backoffice/contents', ['type' => 'page', 'title' => 'X', 'slug' => '../etc'], $h)->assertUnprocessable();

        $this->getJson('/api/pages/conditions-generales', $this->pharmaHeaders())->assertNotFound(); // brouillon
        $this->patchJson("/api/backoffice/contents/{$draft['id']}", ['published' => true], $h)->assertOk();
        $this->getJson('/api/pages/conditions-generales', $this->pharmaHeaders())->assertOk()->assertJsonPath('body', 'Texte des CGU');
        $site = $this->getJson('/api/site', $this->pharmaHeaders())->assertOk();
        $this->assertSame(['Conditions générales'], array_column($site->json('pages'), 'title'));
        $this->assertSame('Comment réserver ?', $site->json('faq.0.title'));
        $this->assertNotNull(Content::find($draft['id'])->published_at);
    }

    public function test_images_de_l_accueil_photo_lien_et_publication(): void
    {
        AppContext::use(AppContext::PHARMA);
        \Illuminate\Support\Facades\Storage::fake('public');
        $h = $this->as('admin_general');

        // Liens piégés refusés ; lien interne et https acceptés.
        foreach (['//pirate.com', 'javascript:alert(1)', 'http://x.cg', '/\\pirate.com', 'data:text/html,x'] as $bad) {
            $this->postJson('/api/backoffice/contents', ['type' => 'slide', 'title' => 'Promo', 'link' => $bad], $h)->assertUnprocessable()->assertJsonValidationErrors('link');
        }
        $slide = $this->postJson('/api/backoffice/contents', ['type' => 'slide', 'title' => 'Paludisme : faites-vous dépister', 'body' => 'Tests rapides en pharmacie', 'link' => '/produits?category=paludisme', 'published' => true], $h)->assertCreated()->json('content');
        $this->postJson('/api/backoffice/contents', ['type' => 'slide', 'title' => 'Externe', 'link' => 'https://muzaya.cg/offre'], $h)->assertCreated();

        // Publiée mais sans photo : pas encore dans le carrousel.
        $this->assertSame([], $this->getJson('/api/site', $this->pharmaHeaders())->json('slides'));

        // Faux fichier et image trop petite refusés ; une photo de page ou de FAQ n'existe pas.
        $fake = \Illuminate\Http\UploadedFile::fake()->create('x.jpg', 10, 'application/x-php');
        $this->post("/api/backoffice/contents/{$slide['id']}/image", ['image' => $fake], $h + ['Accept' => 'application/json'])->assertUnprocessable();
        $small = \Illuminate\Http\UploadedFile::fake()->image('p.jpg', 200, 100);
        $this->post("/api/backoffice/contents/{$slide['id']}/image", ['image' => $small], $h + ['Accept' => 'application/json'])->assertUnprocessable();
        $faq = $this->postJson('/api/backoffice/contents', ['type' => 'faq', 'title' => 'Q ?'], $h)->json('content');
        $this->post("/api/backoffice/contents/{$faq['id']}/image", ['image' => \Illuminate\Http\UploadedFile::fake()->image('a.jpg', 1200, 900)], $h + ['Accept' => 'application/json'])->assertUnprocessable();

        $first = $this->post("/api/backoffice/contents/{$slide['id']}/image", ['image' => \Illuminate\Http\UploadedFile::fake()->image('a.jpg', 1200, 900)], $h + ['Accept' => 'application/json'])->assertOk()->json('content.image');
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($first);
        $second = $this->post("/api/backoffice/contents/{$slide['id']}/image", ['image' => \Illuminate\Http\UploadedFile::fake()->image('b.png', 1200, 900)], $h + ['Accept' => 'application/json'])->assertOk()->json('content.image');
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($first); // l'ancienne photo est supprimée

        $slides = $this->getJson('/api/site', $this->pharmaHeaders())->json('slides');
        $this->assertCount(1, $slides);
        $this->assertSame('/produits?category=paludisme', $slides[0]['link']);
        $this->assertStringEndsWith($second, $slides[0]['image_url']);
        $this->assertArrayNotHasKey('image', $slides[0]);

        // Le support n'a pas le droit de gérer les contenus.
        $this->post("/api/backoffice/contents/{$slide['id']}/image", ['image' => \Illuminate\Http\UploadedFile::fake()->image('c.jpg', 1200, 900)], $this->as('support') + ['Accept' => 'application/json'])->assertForbidden();

        $this->app['auth']->forgetGuards(); // le garde de test garde le dernier compte connecté
        $this->deleteJson("/api/backoffice/contents/{$slide['id']}", [], $h)->assertOk();
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($second);
    }

    /* ---------- Rapports ---------- */

    public function test_rapports_json_csv_pdf_et_droits(): void
    {
        AppContext::use(AppContext::PHARMA);
        $p = $this->productOf($this->seller(), ['name' => 'Doliprane', 'stock' => 10]);
        $this->actingAs($this->client(['name' => '=HYPERLINK("http://x")']), 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $p->id, 'quantity' => 2]]], $this->pharmaHeaders())->assertCreated();
        $h = $this->as('finance');

        foreach (['orders', 'sales', 'pharmacies', 'subscriptions', 'stock', 'activity'] as $type) {
            $this->getJson("/api/backoffice/reports/{$type}", $h)->assertOk()->assertJsonStructure(['title', 'columns', 'rows', 'summary']);
        }
        $this->getJson('/api/backoffice/reports/orders', $h)->assertJsonPath('summary.Commandes', 1);

        $csv = $this->get('/api/backoffice/reports/orders?format=csv', $h)->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString("'=HYPERLINK", $body); // formule neutralisée
        $this->assertStringContainsString(';', $body);

        $pdf = $this->get('/api/backoffice/reports/pharmacies?format=pdf', $h)->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->getJson('/api/backoffice/reports/inconnu', $h)->assertNotFound();
        $this->getJson('/api/backoffice/reports/orders?from=2020-01-01&to=2026-12-31', $h)->assertUnprocessable();
        $this->getJson('/api/backoffice/reports/orders', $this->as('support'))->assertForbidden();
    }

    /* ---------- Paramètres ---------- */

    public function test_parametres_appliques_a_la_plateforme(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $this->productOf($seller);
        $this->productOf($seller);
        $this->assertNull($seller->shop->fresh()->certified_at); // seuil par défaut : 50
        $h = $this->as('technique'); // settings.manage

        $this->patchJson('/api/backoffice/settings', ['reservation_hours' => 0], $h)->assertUnprocessable();
        $this->patchJson('/api/backoffice/settings', ['support_email' => 'pas-un-email'], $h)->assertUnprocessable();
        $this->patchJson('/api/backoffice/settings', ['certification_min_products' => 2, 'support_phone' => '06 600 00 00', 'reservation_hours' => 24, 'maintenance_message' => 'Maintenance dimanche 8h-10h'], $h)->assertOk();

        // Nouveau seuil appliqué tout de suite ; réglages publics visibles sur le site.
        $this->assertNotNull($seller->shop->fresh()->certified_at);
        $this->getJson('/api/site', $this->pharmaHeaders())->assertJsonPath('settings.support_phone', '06 600 00 00')->assertJsonPath('settings.maintenance_message', 'Maintenance dimanche 8h-10h')->assertJsonMissingPath('settings.reservation_hours');

        // Délai des réservations : 24 h au lieu de 48 h.
        $p = $this->productOf($this->seller(), ['stock' => 5]);
        $id = $this->actingAs($this->client(), 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $p->id, 'quantity' => 1]]], $this->pharmaHeaders())->json('order.id');
        Order::whereKey($id)->update(['created_at' => now()->subHours(30)]);
        $this->artisan('reservations:expire', ['--app' => 'pharmaconnect'])->assertSuccessful();
        $this->assertSame('cancelled', Order::find($id)->status);

        $this->getJson('/api/backoffice/settings', $this->as('support'))->assertForbidden();
    }
}
