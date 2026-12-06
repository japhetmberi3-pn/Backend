<?php

namespace App\Console\Commands;

use App\Services\OrderMailer;
use App\Support\AppContext;
use Illuminate\Console\Command;

class RetryPendingEmails extends Command
{
    protected $signature = 'emails:retry {--app=shopx : shopx ou pharmaconnect (base de données à traiter)}';

    protected $description = 'Renvoie les e-mails de commande en attente (Gmail indisponible au moment de la commande).';

    public function handle(): int
    {
        AppContext::use($this->option('app') === AppContext::PHARMA ? AppContext::PHARMA : AppContext::SHOPX);

        $result = app(OrderMailer::class)->retryPending();

        $this->info("{$result['sent']} e-mail(s) envoyé(s), {$result['remaining']} toujours en attente.");

        return self::SUCCESS;
    }
}
