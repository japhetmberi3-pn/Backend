<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** Message dans l'application au sujet de l'abonnement (rappel d'échéance, paiement refusé…). */
class SubscriptionNotification extends Notification
{
    use Queueable;

    public function __construct(public string $kind, public string $message)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['type' => 'subscription', 'kind' => $this->kind, 'message' => $this->message, 'url' => '/pharmacie/abonnement'];
    }
}
