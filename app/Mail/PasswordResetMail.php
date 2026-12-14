<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Lien « Réinitialiser mon mot de passe » (valable PasswordResetController::EXPIRES_MINUTES). */
class PasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $url, public int $minutes)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Réinitialiser votre mot de passe ' . config('app.name'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.auth.password-reset');
    }
}
