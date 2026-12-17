<?php

namespace App\Console\Commands;

use App\Models\Backoffice\StaffUser;
use App\Services\CallLog;
use App\Support\AppContext;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;

/** Essai sans compte Ringover (poste de développement) : joue les événements d'un appel entrant. */
class SimulateCall extends Command
{
    protected $signature = 'ringover:simulate {numero : Numéro de l’appelant} {--pour= : E-mail du collaborateur appelé (vide : standard)} {--manque : L’appel n’est pas décroché} {--sonnerie=8 : Secondes de sonnerie} {--duree=20 : Secondes de conversation}';

    protected $description = 'Simule un appel entrant dans le back-office (développement)';

    public function handle(): int
    {
        if (!app()->isLocal() && !app()->runningUnitTests()) {
            $this->error('Commande réservée au développement (APP_ENV=local).');

            return self::FAILURE;
        }
        AppContext::use(AppContext::BACKOFFICE);
        $from = PhoneNumber::normalize($this->argument('numero'));
        $staff = $this->option('pour') ? StaffUser::firstWhere('email', mb_strtolower($this->option('pour'))) : null;
        if (!$from || ($this->option('pour') && !$staff)) {
            $this->error($from ? 'Collaborateur introuvable.' : 'Numéro invalide.');

            return self::FAILURE;
        }
        if ($staff && !$staff->ringover_user_id) {
            $staff->update(['ringover_user_id' => 900_000_000 + $staff->id]);
        }
        $data = ['call_id' => '9' . now()->format('ymdHis') . random_int(1000, 9999), 'direction' => 'inbound', 'from_number' => $from, 'to_number' => '242220000000',
            'start_time' => now()->timestamp, 'user_id' => $staff?->ringover_user_id];
        $send = fn (string $event, array $extra = []) => CallLog::handle(['resource' => 'call', 'event' => $event, 'data' => $extra + $data]);

        $send('ringing');
        $this->info('Le téléphone sonne : regardez le back-office.');
        sleep((int) $this->option('sonnerie'));
        if ($this->option('manque')) {
            $send('missed', ['hangup_time' => now()->timestamp]);
            $this->info('Appel manqué.');

            return self::SUCCESS;
        }
        $send('answered');
        $this->info('Décroché.');
        sleep($s = (int) $this->option('duree'));
        $send('hangup', ['hangup_time' => now()->timestamp, 'duration_in_seconds' => max(1, $s)]);
        $this->info('Raccroché.');

        return self::SUCCESS;
    }
}
