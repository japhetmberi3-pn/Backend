<?php

namespace App\Mail;

use App\Services\GmailTokenStore;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * Envoie les e-mails via l'API Gmail (OAuth),
 * depuis le compte Gmail connecté par l'admin.
 */
class GmailApiTransport extends AbstractTransport
{
    public function __construct(private GmailTokenStore $store)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $raw = rtrim(strtr(base64_encode($message->toString()), '+/', '-_'), '=');

        try {
            $token = $this->store->accessToken();
        } catch (\RuntimeException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        $response = Http::withToken($token)
            ->timeout(15)
            ->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', [
                'raw' => $raw,
            ]);

        if ($response->failed()) {
            throw new TransportException(
                'API Gmail : ' . $response->status() . ' ' . $response->json('error.message', $response->body())
            );
        }
    }

    public function __toString(): string
    {
        return 'gmail-api';
    }
}
