<?php

namespace App\Console\Commands;

use App\Models\Backoffice\RingoverCall;
use App\Services\Settings;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Conservation des données téléphoniques (Paramètres → Téléphonie et CRM). */
class PurgeCalls extends Command
{
    protected $signature = 'calls:purge';

    protected $description = 'Supprime les enregistrements, transcriptions et appels au-delà de leur durée de conservation';

    public function handle(): int
    {
        AppContext::use(AppContext::BACKOFFICE);
        $media = RingoverCall::where('started_at', '<', now()->subDays((int) Settings::get('call_media_days')))
            ->where(fn ($q) => $q->whereNotNull('record_url')->orWhereNotNull('transcription')->orWhereNotNull('summary'))
            ->update(['record_url' => null, 'transcription' => null, 'summary' => null]);
        $calls = RingoverCall::where('started_at', '<', now()->subMonths((int) Settings::get('call_log_months')))->delete();
        $this->info("{$media} contenu(s) effacé(s), {$calls} appel(s) supprimé(s).");

        return self::SUCCESS;
    }
}
