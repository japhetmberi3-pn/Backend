<?php

namespace App\Console\Commands;

use App\Services\CallLog;
use App\Services\Ringover;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Récupère les appels dont le webhook n'est pas arrivé (serveur arrêté, coupure réseau). */
class SyncRingoverCalls extends Command
{
    protected $signature = 'ringover:sync {--hours=3 : Période à relire (360 au plus)}';

    protected $description = 'Complète le journal des appels depuis Ringover';

    public function handle(): int
    {
        if (!Ringover::configured()) {
            $this->info('Ringover n’est pas configuré : rien à faire.');

            return self::SUCCESS;
        }
        AppContext::use(AppContext::BACKOFFICE);
        $hours = max(1, min(360, (int) $this->option('hours')));
        $n = 0;
        // Du plus ancien au plus récent, pour que « rappelé depuis » soit juste.
        foreach (array_reverse(Ringover::calls(now()->subHours($hours)->toImmutable(), now()->toImmutable())) as $row) {
            $n += CallLog::import((array) $row) ? 1 : 0;
        }
        $this->info("{$n} appel(s) ajouté(s) ou complété(s).");

        return self::SUCCESS;
    }
}
