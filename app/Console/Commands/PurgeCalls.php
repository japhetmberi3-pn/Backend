<?php

namespace App\Console\Commands;

use App\Models\Backoffice\RingoverCall;
use App\Services\Settings;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Conservation du journal des appels (Paramètres → Téléphonie et CRM). */
class PurgeCalls extends Command
{
    protected $signature = 'calls:purge';

    protected $description = 'Supprime les appels au-delà de leur durée de conservation';

    public function handle(): int
    {
        AppContext::use(AppContext::BACKOFFICE);
        $calls = RingoverCall::where('started_at', '<', now()->subMonths((int) Settings::get('call_log_months')))->delete();
        $this->info("{$calls} appel(s) supprimé(s).");

        return self::SUCCESS;
    }
}
