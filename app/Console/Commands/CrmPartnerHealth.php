<?php

namespace App\Console\Commands;

use App\Services\PartnerHealth;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Santé des pharmacies partenaires : commercial alerté si une pharmacie décroche. */
class CrmPartnerHealth extends Command
{
    protected $signature = 'crm:partner-health';

    protected $description = 'Calcule l’activité des pharmacies partenaires et alerte leur commercial en cas de baisse ou d’inactivité';

    public function handle(): int
    {
        AppContext::use(AppContext::BACKOFFICE);
        $this->info(PartnerHealth::refresh() . ' alerte(s) envoyée(s).');

        return self::SUCCESS;
    }
}
