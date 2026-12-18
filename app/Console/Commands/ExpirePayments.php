<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Payments\MobileMoney;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Paiements Mobile Money restés sans réponse : interrogés une dernière fois, puis expirés. */
class ExpirePayments extends Command
{
    protected $signature = 'payments:expire {--app=pharmaconnect : site concerné}';

    protected $description = 'Met à jour les paiements Mobile Money en attente, expire les plus anciens et annule les commandes jamais payées';

    public function handle(): int
    {
        AppContext::use((string) $this->option('app'));
        $n = 0;
        Payment::where('status', 'pending')->where('created_at', '<', now()->subMinute())->chunkById(100, function ($payments) use (&$n) {
            foreach ($payments as $p) {
                $n += (int) (MobileMoney::refresh($p)->status !== 'pending');
            }
        });
        $cancelled = MobileMoney::cancelUnpaid();
        $this->info("{$n} paiement(s) mis à jour, {$cancelled} commande(s) non payée(s) annulée(s).");

        return self::SUCCESS;
    }
}
