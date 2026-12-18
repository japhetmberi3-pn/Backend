<?php

namespace App\Console\Commands;

use App\Services\CallLog;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Appels passés avec le téléphone de l'appareil sans compte rendu : clôturés pour ne pas rester « en cours ». */
class ClosePhonedCalls extends Command
{
    protected $signature = 'calls:close-phoned';

    protected $description = 'Clôture les appels passés avec le téléphone de l’appareil restés sans compte rendu';

    public function handle(): int
    {
        AppContext::use(AppContext::BACKOFFICE);
        $this->info(CallLog::closeStalePhoned() . ' appel(s) clôturé(s).');

        return self::SUCCESS;
    }
}
