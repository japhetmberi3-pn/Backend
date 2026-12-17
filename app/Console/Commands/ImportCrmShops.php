<?php

namespace App\Console\Commands;

use App\Services\Crm;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Crée la fiche partenaire des pharmacies déjà inscrites. */
class ImportCrmShops extends Command
{
    protected $signature = 'crm:import-shops';

    protected $description = 'Crée dans le CRM la fiche des pharmacies inscrites qui n’en ont pas';

    public function handle(): int
    {
        AppContext::use(AppContext::BACKOFFICE);
        $this->info(Crm::importShops() . ' fiche(s) créée(s).');

        return self::SUCCESS;
    }
}
