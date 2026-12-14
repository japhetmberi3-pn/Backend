<?php

namespace App\Console\Commands;

use App\Models\UserHistory;
use App\Support\AppContext;
use Illuminate\Console\Command;

class PurgeUserHistory extends Command
{
    protected $signature = 'history:purge {--app=shopx : shopx ou pharmaconnect}';

    protected $description = 'Supprime les entrées d’historique de plus de 30 jours';

    public function handle(): int
    {
        AppContext::use($this->option('app') === AppContext::PHARMA ? AppContext::PHARMA : AppContext::SHOPX);
        $n = UserHistory::where('updated_at', '<', now()->subDays(UserHistory::RETENTION_DAYS))->delete();
        $this->info("Entrées d’historique supprimées : {$n}");

        return self::SUCCESS;
    }
}
