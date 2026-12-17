<?php

namespace App\Services;

use App\Models\Backoffice\StaffNotification;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffPushSubscription;
use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use Illuminate\Support\Collection;

/**
 * Notifications du back-office : une ligne dans la cloche de chaque destinataire,
 * plus une alerte sur ses appareils si la catégorie est activée (Web Push).
 * Les erreurs n'interrompent jamais l'action métier qui les déclenche.
 */
class StaffNotifier
{
    /** Catégories : [libellé, description, réservé à l'équipe (platform) / aux officines (pharmacy) / null = tous]. */
    public const CATEGORIES = [
        'support' => ['Assistance', 'Nouvelles demandes et réponses des demandeurs.', null],
        'orders' => ['Commandes', 'Nouvelles commandes de l’officine.', 'pharmacy'],
        'stock' => ['Stock', 'Ruptures et stocks faibles de l’officine.', 'pharmacy'],
        'cash' => ['Caisse', 'Écart constaté à la fermeture de caisse.', 'pharmacy'],
        'subscriptions' => ['Abonnements', 'Abonnements arrivant à échéance.', 'platform'],
        'deliveries' => ['Livraisons', 'Nouvelles livraisons à organiser, remises et livraisons manquées.', 'platform'],
        'crm' => ['CRM et relances', 'Relances à faire, en retard, et pharmacies à inscrire.', 'platform'],
        'calls' => ['Appels', 'Appels manqués et messages vocaux.', 'platform'],
    ];

    /** Membres de l'équipe PharmaConnect qui ont cette permission. */
    public static function toPlatform(string $permission, string $category, string $title, string $message, string $url, ?int $exceptStaffId = null): void
    {
        self::safely(function () use ($permission, $category, $title, $message, $url, $exceptStaffId) {
            $staff = StaffUser::where('active', true)->with('role')->get()
                ->filter(fn (StaffUser $s) => $s->id !== $exceptStaffId && $s->isPlatform() && $s->hasPermission($permission));
            self::deliver($staff, $category, $title, $message, $url);
        });
    }

    /** Employés d'une officine dont le rôle donne cette permission (pas l'équipe PharmaConnect). */
    public static function toPharmacy(int $shopId, string $permission, string $category, string $title, string $message, string $url): void
    {
        self::safely(function () use ($shopId, $permission, $category, $title, $message, $url) {
            $staff = StaffPharmacy::where('shop_id', $shopId)->where('active', true)->with(['staff', 'role.permissions'])->get()
                ->filter(fn (StaffPharmacy $m) => $m->staff?->active && $m->role?->permissions->contains('slug', $permission))
                ->map(fn (StaffPharmacy $m) => $m->staff);
            self::deliver($staff, $category, $title, $message, $url);
        });
    }

    /** Un membre précis (ex. l'auteur d'une demande d'assistance). */
    public static function toStaff(?int $staffId, string $category, string $title, string $message, string $url): void
    {
        if (! $staffId) {
            return;
        }
        self::safely(fn () => self::deliver(StaffUser::where('active', true)->whereKey($staffId)->get(), $category, $title, $message, $url));
    }

    /** Catégories proposées à ce membre, avec l'état de l'alerte sur l'appareil (activée par défaut). */
    public static function preferences(StaffUser $staff): array
    {
        $saved = (array) ($staff->notification_preferences ?? []);
        $hasPharmacy = $staff->pharmacies()->where('active', true)->exists();

        return collect(self::CATEGORIES)
            ->filter(fn ($c) => $c[2] === null || ($c[2] === 'platform' ? $staff->isPlatform() : $hasPharmacy))
            ->map(fn ($c, $key) => ['key' => $key, 'label' => $c[0], 'description' => $c[1], 'push' => (bool) ($saved[$key]['push'] ?? true)])
            ->values()->all();
    }

    public static function allowsPush(StaffUser $staff, string $category): bool
    {
        return (bool) (((array) ($staff->notification_preferences ?? []))[$category]['push'] ?? true);
    }

    private static function deliver(Collection $staff, string $category, string $title, string $message, string $url): void
    {
        $staff = $staff->filter()->unique('id');
        if ($staff->isEmpty()) {
            return;
        }
        $url = WebPush::safeUrl($url);
        foreach ($staff as $s) {
            StaffNotification::create(['staff_user_id' => $s->id, 'type' => $category, 'title' => mb_substr($title, 0, 160), 'message' => mb_substr($message, 0, 500), 'url' => $url]);
        }

        if (! WebPush::configured()) {
            return;
        }
        $ids = $staff->filter(fn (StaffUser $s) => self::allowsPush($s, $category))->pluck('id')->all();
        if (! $ids) {
            return;
        }
        $context = AppContext::current();
        \Illuminate\Support\defer(function () use ($ids, $title, $message, $url, $category, $context) {
            AppContext::use($context);
            foreach (StaffPushSubscription::whereIn('staff_user_id', $ids)->get() as $sub) {
                WebPush::send($sub, ['title' => $title, 'body' => $message, 'url' => $url, 'tag' => 'bo-' . $category]);
            }
        });
    }

    private static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
