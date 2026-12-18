<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Notifications\Notification;

/** Pharmacie : une ordonnance est jointe à une commande, à vérifier. */
class PrescriptionReceivedNotification extends Notification
{
    public function __construct(public Order $order) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'prescription_received',
            'order_id' => $this->order->id,
            'message' => "Ordonnance à vérifier pour la commande #{$this->order->id}.",
            'url' => '/commandes/' . $this->order->id,
        ];
    }
}
