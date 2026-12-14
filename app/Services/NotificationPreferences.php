<?php

namespace App\Services;

use App\Models\User;

/**
 * Catégories de notifications, comme dans les grandes applications : chaque catégorie
 * peut être coupée sur l'appareil (alerte Web Push). La notification reste toujours
 * visible dans la cloche de l'application.
 */
class NotificationPreferences
{
    /** catégorie => [libellé, description, rôles concernés (null = tous)] */
    public const CATEGORIES = [
        'orders' => ['Commandes', 'Nouvelles commandes, confirmation, préparation, commande prête.', null],
        'messages' => ['Messages', 'Nouveau message dans la messagerie.', null],
        'stock' => ['Stock', 'État du stock, ruptures et stock faible.', ['vendeur', 'seller']],
        'account' => ['Certification et abonnement', 'Certification de la pharmacie, rappels d’abonnement.', ['vendeur', 'seller']],
        'support' => ['Assistance', 'Réponses à vos demandes d’assistance.', null],
        'announcements' => ['Annonces', 'Informations de l’équipe PharmaConnect.', null],
    ];

    public const TYPE_CATEGORY = [
        'new_order' => 'orders',
        'order_status' => 'orders',
        'delivery' => 'orders',
        'delivery_update' => 'orders',
        'product_purchased' => 'orders',
        'message_received' => 'messages',
        'stock_report' => 'stock',
        'certification' => 'account',
        'subscription' => 'account',
        'support' => 'support',
        'announcement' => 'announcements',
    ];

    public static function categoryOf(?string $type): ?string
    {
        return self::TYPE_CATEGORY[$type ?? ''] ?? null;
    }

    /** Catégories proposées à cet utilisateur, avec leur état (activé par défaut). */
    public static function for(User $user): array
    {
        $saved = (array) ($user->notification_preferences ?? []);

        return collect(self::CATEGORIES)
            ->filter(fn ($c) => $c[2] === null || in_array($user->role, $c[2], true))
            ->map(fn ($c, $key) => ['key' => $key, 'label' => $c[0], 'description' => $c[1], 'push' => (bool) ($saved[$key]['push'] ?? true)])
            ->values()
            ->all();
    }

    /** Alerte sur l'appareil autorisée pour cette catégorie ? (catégorie inconnue : oui) */
    public static function allowsPush(User $user, ?string $category): bool
    {
        if ($category === null) {
            return true;
        }

        return (bool) (((array) ($user->notification_preferences ?? []))[$category]['push'] ?? true);
    }

    public static function update(User $user, array $push): void
    {
        $saved = (array) ($user->notification_preferences ?? []);
        foreach ($push as $key => $on) {
            if (isset(self::CATEGORIES[$key])) {
                $saved[$key] = ['push' => (bool) $on];
            }
        }
        $user->forceFill(['notification_preferences' => $saved])->save();
    }
}
