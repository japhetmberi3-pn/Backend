<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Notifications\Notification;

/** Client : son paiement Mobile Money est confirmé. */
class OrderPaidNotification extends Notification
{
    public function __construct(public Order $order) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'order_paid',
            'order_id' => $this->order->id,
            'message' => "Paiement reçu pour votre commande #{$this->order->id}. Merci !",
            'url' => '/commandes/' . $this->order->id,
        ];
    }
}
