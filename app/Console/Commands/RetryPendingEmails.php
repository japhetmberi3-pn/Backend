<?php

namespace App\Console\Commands;

use App\Services\OrderMailer;
use Illuminate\Console\Command;

class RetryPendingEmails extends Command
{
    protected $signature = 'emails:retry';

    protected $description = 'Renvoie les e-mails de commande en attente (Gmail indisponible au moment de la commande).';

    public function handle(OrderMailer $mailer): int
    {
        $result = $mailer->retryPending();

        $this->info("{$result['sent']} e-mail(s) envoyé(s), {$result['remaining']} toujours en attente.");

        return self::SUCCESS;
    }
}
