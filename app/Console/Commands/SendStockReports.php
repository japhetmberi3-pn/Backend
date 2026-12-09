<?php

namespace App\Console\Commands;

use App\Services\StockReporter;
use App\Support\AppContext;
use Illuminate\Console\Command;

/**
 * Envoie aux pharmacies le rapport « état du stock » 24 h après une baisse de stock
 * (notification dans l'application + e-mail). À planifier toutes les heures.
 */
class SendStockReports extends Command
{
    protected $signature = 'stock:report {--app=shopx : shopx ou pharmaconnect} {--hours= : délai après la première baisse (défaut : Paramètres)}';

    protected $description = 'Envoie le rapport d’état du stock aux pharmacies dont le stock a baissé';

    public function handle(StockReporter $reporter): int
    {
        AppContext::use($this->option('app') === AppContext::PHARMA ? AppContext::PHARMA : AppContext::SHOPX);

        $r = $reporter->run(max(1, (int) ($this->option('hours') ?: \App\Services\Settings::get('stock_report_delay_hours', 24))));

        $this->info("Rapports créés : {$r['reports']} · e-mails envoyés : {$r['emailed']} · e-mails en échec : {$r['failed']}");

        return self::SUCCESS;
    }
}
