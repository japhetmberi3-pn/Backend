<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Notifications\Notification;

/** Client : sa livraison avance (livreur en route avec le code à donner, livraison manquée). */
class DeliveryNotification extends Notification
{
    public function __construct(public Order $order, public string $event) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $o = $this->order;
        $courier = $o->courier;
        $message = match ($this->event) {
            'placed' => "Votre commande #{$o->id} sera livrée à domicile" . ($o->delivery_method_name ? " ({$o->delivery_method_name})" : '') . '. Vous serez prévenu dès qu’un livreur sera choisi.',
            'assigned' => "Un livreur a été choisi pour votre commande #{$o->id}" . ($courier ? " : {$courier->name}" : '') . '. Vous serez prévenu quand il partira.',
            'on_the_way' => "Votre commande #{$o->id} est en route" . ($courier ? " avec {$courier->name} ({$courier->phone})" : '') . ". Donnez le code {$o->delivery_code} au livreur à la remise.",
            'failed' => "La livraison de votre commande #{$o->id} n’a pas pu être faite : {$o->delivery_failed_reason}. La pharmacie va vous recontacter.",
            default => "Votre commande #{$o->id} a été livrée. Merci pour votre confiance !",
        };

        return ['type' => 'delivery', 'order_id' => $o->id, 'status' => $o->delivery_status, 'message' => $message, 'url' => '/commandes/' . $o->id];
    }
}
