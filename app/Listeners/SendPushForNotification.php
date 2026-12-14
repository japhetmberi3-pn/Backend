<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\WebPush;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * Chaque notification du site (cloche) part aussi sur les appareils abonnés de l'utilisateur,
 * comme un message reçu sur le téléphone ou l'ordinateur.
 */
class SendPushForNotification
{
    private const TITLES = [
        'new_order' => 'Nouvelle commande',
        'order_status' => 'Votre commande',
        'delivery' => 'Votre livraison',
        'delivery_update' => 'Livraison',
        'product_purchased' => 'Commande enregistrée',
        'message_received' => 'Nouveau message',
        'stock_report' => 'État du stock',
        'certification' => 'Certification',
        'subscription' => 'Abonnement',
        'support' => 'Assistance',
        'announcement' => 'Annonce',
    ];

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || !$event->notifiable instanceof User || !WebPush::configured()) {
            return;
        }
        $data = method_exists($event->notification, 'toArray') ? $event->notification->toArray($event->notifiable) : [];
        $body = trim((string) ($data['message'] ?? ''));
        if ($body === '') {
            return;
        }
        $type = (string) ($data['type'] ?? '');
        // Catégorie coupée par l'utilisateur dans ses réglages : la notification reste dans la cloche, sans alerte.
        if (!\App\Services\NotificationPreferences::allowsPush($event->notifiable, \App\Services\NotificationPreferences::categoryOf($type))) {
            return;
        }

        WebPush::toUser($event->notifiable, [
            'title' => (string) ($data['push_title'] ?? $data['title'] ?? self::TITLES[$type] ?? 'PharmaConnect'),
            'body' => $body,
            'url' => (string) ($data['url'] ?? '/notifications'),
            'tag' => $type !== '' ? $type . (isset($data['order_id']) ? '-' . $data['order_id'] : '') : null,
        ]);
    }
}
