<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Sécurité : le mot de passe vient d'être réinitialisé (toujours envoyée, non désactivable). */
class PasswordChangedNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'security',
            'title' => 'Mot de passe modifié',
            'message' => 'Le mot de passe de votre compte vient d’être réinitialisé. Si ce n’est pas vous, contactez l’assistance immédiatement.',
            'url' => '/assistance',
        ];
    }
}
