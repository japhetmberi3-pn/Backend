<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Notifications\Notification;

/** Pharmacie (site) : une de ses livraisons avance, faite par le livreur ou par PharmaConnect. */
class DeliveryUpdateNotification extends Notification
{
    public function __construct(public Order $order, public string $title, public string $message) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'delivery_update', 'order_id' => $this->order->id, 'status' => $this->order->delivery_status,
            'title' => $this->title, 'message' => $this->message, 'url' => '/pharmacie/livraisons',
        ];
    }
}
