<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\OrderPrescription;
use Illuminate\Notifications\Notification;

/** Client : la pharmacie a accepté ou refusé son ordonnance. */
class PrescriptionReviewedNotification extends Notification
{
    public function __construct(public Order $order, public OrderPrescription $prescription) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $ok = $this->prescription->status === 'accepted';

        return [
            'type' => 'prescription_reviewed',
            'order_id' => $this->order->id,
            'status' => $this->prescription->status,
            'message' => $ok ? "Votre ordonnance pour la commande #{$this->order->id} est acceptée." : "Votre ordonnance pour la commande #{$this->order->id} a été refusée : ouvrez la commande pour voir pourquoi.",
            'url' => '/commandes/' . $this->order->id,
        ];
    }
}
