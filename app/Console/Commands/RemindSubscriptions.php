<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Notifications\SubscriptionNotification;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Rappels avant échéance (J-15, J-7, J-1) envoyés au pharmacien, une seule fois chacun. */
class RemindSubscriptions extends Command
{
    public const STEPS = [15, 7, 1];

    private function steps(): array
    {
        return \App\Services\Settings::ints('subscription_reminder_days') ?: self::STEPS;
    }

    protected $signature = 'subscriptions:remind';

    protected $description = 'Prévient les pharmacies dont l’abonnement arrive à échéance';

    public function handle(): int
    {
        AppContext::use(AppContext::PHARMA);
        $sent = 0;
        $steps = $this->steps();

        Subscription::with(['shop.user', 'plan'])->where('status', 'active')
            ->whereBetween('ends_at', [now()->toDateString(), now()->addDays(max($steps))->toDateString()])
            ->each(function (Subscription $sub) use (&$sent, $steps) {
                $days = (int) now()->startOfDay()->diffInDays($sub->ends_at, false);
                // Palier atteint : le plus petit palier ≥ jours restants.
                $step = collect($steps)->sort()->first(fn ($s) => $days <= $s);
                if ($step === null || ($sub->last_reminder_days !== null && $sub->last_reminder_days <= $step)) {
                    return;
                }
                $sub->shop?->user?->notify(new SubscriptionNotification('reminder', "Votre abonnement « {$sub->plan->name} » arrive à échéance le {$sub->ends_at->format('d/m/Y')} (" . ($days <= 1 ? 'demain' : "dans {$days} jours") . '). L’équipe PharmaConnect vous contactera pour le renouvellement.'));
                $sub->update(['last_reminder_days' => $step]);
                \App\Services\StaffNotifier::toPlatform('subscriptions.manage', 'subscriptions', 'Abonnement à renouveler', ($sub->shop?->name ?? 'Une pharmacie') . " · « {$sub->plan->name} » échoit le {$sub->ends_at->format('d/m/Y')}", '/admin/subscriptions?id=' . $sub->id);
                $sent++;
            });

        $this->info("{$sent} rappel(s) envoyé(s).");

        return self::SUCCESS;
    }
}
