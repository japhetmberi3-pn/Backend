<?php

namespace App\Mail;

use App\Models\Backoffice\StaffUser;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Lien « Choisir un nouveau mot de passe » d'un compte du back-office. */
class StaffPasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public StaffUser $user, public string $url, public int $minutes)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Réinitialiser votre mot de passe du back-office PharmaConnect');
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.auth.staff-password-reset');
    }
}
