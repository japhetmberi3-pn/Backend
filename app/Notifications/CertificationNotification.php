<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** Message dans l'application : certification obtenue ou retirée. */
class CertificationNotification extends Notification
{
    use Queueable;

    public function __construct(public bool $granted, public int $threshold, public ?string $plan = null)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'certification',
            'granted' => $this->granted,
            'message' => $this->granted
                ? "Félicitations : votre pharmacie est désormais certifiée PharmaConnect ({$this->threshold} produits en vente). Le badge apparaît sur votre fiche publique"
                    . ($this->plan ? " et votre abonnement « {$this->plan} » est activé. L’équipe PharmaConnect vous contactera pour les modalités." : '. L’équipe PharmaConnect vous contactera pour votre abonnement.')
                : "Votre pharmacie est repassée sous {$this->threshold} produits en vente : la certification PharmaConnect est suspendue jusqu'à ce que vous atteigniez à nouveau ce seuil.",
            'url' => $this->granted ? '/pharmacie/abonnement' : '/pharmacie/catalogue',
        ];
    }
}
