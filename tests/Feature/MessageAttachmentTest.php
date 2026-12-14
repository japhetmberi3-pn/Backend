<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Support\AppContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Pièces jointes de la messagerie : photo, image, document. */
class MessageAttachmentTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        Storage::fake('local');
        $this->withoutDefer();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function chat(): array
    {
        $a = $this->client();
        $b = $this->seller();
        $id = $this->as($a)->postJson('/api/conversations', ['seller_id' => $b->id], $this->pharmaHeaders())->assertSuccessful()->json('id')
            ?? Conversation::max('id');

        return [$a, $b, (int) $id];
    }

    public function test_une_photo_s_envoie_seule_et_reste_privee(): void
    {
        [$a, $b, $c] = $this->chat();
        $photo = UploadedFile::fake()->image('ordonnance.jpg', 800, 600);

        $r = $this->as($a)->post("/api/conversations/{$c}/messages", ['attachment' => $photo], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attachment.name', 'ordonnance.jpg')
            ->assertJsonPath('data.attachment.is_image', true)
            ->assertJsonPath('data.message', '')
            ->assertJsonMissingPath('data.attachment_path');

        $message = Message::findOrFail($r->json('data.id'));
        $this->assertStringStartsWith('pharmaconnect/message-attachments/', $message->attachment_path);
        Storage::disk('local')->assertExists($message->attachment_path);
        // Jamais dans le dossier public.
        $this->assertFalse(Storage::disk('public')->exists($message->attachment_path));

        // Le destinataire l'ouvre ; un inconnu ou un visiteur non.
        $this->as($b)->get("/api/messages/{$message->id}/attachment", $this->pharmaHeaders())
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->as($this->client())->getJson("/api/messages/{$message->id}/attachment", $this->pharmaHeaders())->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/messages/{$message->id}/attachment", $this->pharmaHeaders())->assertUnauthorized();

        // La liste des messages donne le lien, pas le chemin du fichier.
        $list = $this->as($b)->getJson("/api/conversations/{$c}/messages", $this->pharmaHeaders())->assertOk()->json();
        $this->assertSame("/messages/{$message->id}/attachment", $list[0]['attachment']['url']);
        $this->assertArrayNotHasKey('attachment_path', $list[0]);

        // Supprimer le message supprime le fichier.
        $this->as($a)->deleteJson("/api/messages/{$message->id}", [], $this->pharmaHeaders())->assertSuccessful();
        Storage::disk('local')->assertMissing($message->attachment_path);
    }

    public function test_un_document_est_telecharge_et_non_affiche(): void
    {
        [$a, $b, $c] = $this->chat();
        $pdf = UploadedFile::fake()->createWithContent('facture.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $id = $this->as($a)->post("/api/conversations/{$c}/messages", ['message' => 'Voici la facture', 'attachment' => $pdf], $this->pharmaHeaders() + ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.attachment.is_image', false)->json('data.id');

        $res = $this->as($b)->get("/api/messages/{$id}/attachment", $this->pharmaHeaders())->assertOk();
        $this->assertStringContainsString('inline', $res->headers->get('Content-Disposition'));

        $txt = UploadedFile::fake()->createWithContent('notes.txt', 'Prendre 2 comprimés');
        $id2 = $this->as($a)->post("/api/conversations/{$c}/messages", ['attachment' => $txt], $this->pharmaHeaders() + ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $res2 = $this->as($b)->get("/api/messages/{$id2}/attachment", $this->pharmaHeaders())->assertOk();
        $this->assertStringContainsString('attachment', $res2->headers->get('Content-Disposition'));
    }

    public function test_les_fichiers_dangereux_ou_trop_lourds_sont_refuses(): void
    {
        [$a, , $c] = $this->chat();
        $h = $this->pharmaHeaders() + ['Accept' => 'application/json'];

        // Script PHP déguisé en image, page HTML, SVG, fichier trop lourd, message vide.
        $fakes = [
            UploadedFile::fake()->createWithContent('photo.jpg', '<?php system($_GET["c"]); ?>'),
            UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>'),
            UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->create('enorme.pdf', 11000, 'application/pdf'),
        ];
        foreach ($fakes as $f) {
            $this->as($a)->post("/api/conversations/{$c}/messages", ['attachment' => $f], $h)->assertUnprocessable()->assertJsonValidationErrors('attachment');
        }
        $this->as($a)->post("/api/conversations/{$c}/messages", ['message' => '   '], $h)->assertUnprocessable();
        $this->assertSame(0, Message::count());
    }
}
