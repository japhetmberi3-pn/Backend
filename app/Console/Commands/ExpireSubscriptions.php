<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Abonnements arrivés à échéance sans renouvellement : passés en « expiré » (§13). */
class ExpireSubscriptions extends Command
{
    protected $signature = 'subscriptions:expire';

    protected $description = 'Marque comme expirés les abonnements dont l’échéance est dépassée';

    public function handle(): int
    {
        AppContext::use(AppContext::PHARMA);
        $n = Subscription::whereIn('status', ['active', 'suspended'])->where('ends_at', '<', now()->toDateString())->update(['status' => 'expired']);
        $this->info("{$n} abonnement(s) expiré(s).");

        return self::SUCCESS;
    }
}
