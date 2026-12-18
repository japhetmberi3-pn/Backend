<?php

namespace App\Console\Commands;

use App\Models\OrderPrescription;
use App\Services\Settings;
use App\Support\AppContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Données de santé : les photos d'ordonnance sont effacées après le délai de conservation. */
class PurgePrescriptions extends Command
{
    protected $signature = 'prescriptions:purge {--app=pharmaconnect : site concerné}';

    protected $description = 'Efface les ordonnances des commandes terminées ou annulées depuis plus que le délai de conservation';

    public function handle(): int
    {
        AppContext::use((string) $this->option('app'));
        $days = (int) Settings::get('prescription_days');
        $n = 0;
        OrderPrescription::whereNotNull('path')
            // Commande terminée ou annulée depuis le délai, ou ordonnance très ancienne (commande restée ouverte).
            ->where(fn ($q) => $q->whereHas('order', fn ($o) => $o->whereIn('status', ['delivered', 'cancelled'])->where('updated_at', '<', now()->subDays($days)))
                ->orWhere('created_at', '<', now()->subDays($days + 60)))
            ->chunkById(100, function ($rows) use (&$n) {
                foreach ($rows as $p) {
                    Storage::disk('local')->delete($p->path);
                    $p->update(['path' => null, 'purged_at' => now()]);
                    $n++;
                }
            });
        $this->info("{$n} ordonnance(s) effacée(s).");

        return self::SUCCESS;
    }
}
