<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Notifications\Notification;

/** Client : le statut de sa commande a changé (confirmée, prête, retirée, annulée…). */
class OrderStatusNotification extends Notification
{
    public const MESSAGES = [
        'confirmed' => 'est confirmée par la pharmacie.',
        'preparing' => 'est en préparation.',
        'shipped' => 'est prête : vous pouvez la retirer ou elle est en route.',
        'delivered' => 'est terminée. Merci pour votre confiance !',
        'cancelled' => 'a été annulée.',
    ];

    public function __construct(public Order $order) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'order_status',
            'order_id' => $this->order->id,
            'status' => $this->order->status,
            'message' => "Votre commande #{$this->order->id} " . (self::MESSAGES[$this->order->status] ?? 'a été mise à jour.'),
            'url' => '/commandes/' . $this->order->id,
        ];
    }
}
