<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Notifications\Notification;

/** Pharmacien : une commande contenant ses produits vient d'arriver. */
class NewOrderNotification extends Notification
{
    public function __construct(public Order $order, public int $lines, public string $clientName) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'new_order',
            'order_id' => $this->order->id,
            'message' => "Commande #{$this->order->id} de {$this->clientName} : {$this->lines} produit" . ($this->lines > 1 ? 's' : '') . ' à préparer.',
            'url' => '/pharmacie/commandes',
        ];
    }
}
