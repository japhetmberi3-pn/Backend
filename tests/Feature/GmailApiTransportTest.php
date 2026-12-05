<?php

namespace Tests\Feature;

use App\Services\GmailTokenStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class GmailApiTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['mail.default' => 'gmail']);
    }

    public function test_un_mail_est_envoye_via_l_api_gmail(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'access-123',
                'expires_in' => 3599,
            ]),
            'gmail.googleapis.com/*' => Http::response(['id' => 'abc']),
        ]);

        app(GmailTokenStore::class)->save('expediteur@gmail.com', 'refresh-xyz');

        Mail::raw('Bonjour', fn ($m) => $m->to('client@exemple.com')->subject('Test ShopX'));

        Http::assertSent(fn (Request $r) =>
            $r->url() === 'https://oauth2.googleapis.com/token'
            && $r['refresh_token'] === 'refresh-xyz'
            && $r['grant_type'] === 'refresh_token');

        Http::assertSent(function (Request $r) {
            if (!str_contains($r->url(), 'gmail/v1/users/me/messages/send')) {
                return false;
            }

            $mime = base64_decode(strtr($r['raw'], '-_', '+/'));

            return $r->hasHeader('Authorization', 'Bearer access-123')
                && str_contains($mime, 'To: client@exemple.com')
                && str_contains($mime, 'Subject: Test ShopX');
        });
    }

    public function test_sans_compte_connecte_l_envoi_echoue_clairement(): void
    {
        Http::fake();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Aucun compte Gmail expéditeur connecté');

        Mail::raw('Bonjour', fn ($m) => $m->to('client@exemple.com'));
    }

    public function test_une_erreur_de_l_api_gmail_est_remontee(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'a', 'expires_in' => 3599]),
            'gmail.googleapis.com/*' => Http::response(['error' => ['message' => 'Gmail API has not been used in project']], 403),
        ]);

        app(GmailTokenStore::class)->save('expediteur@gmail.com', 'refresh-xyz');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('API Gmail : 403 Gmail API has not been used');

        Mail::raw('Bonjour', fn ($m) => $m->to('client@exemple.com'));
    }
}
