<?php

namespace App\Console\Commands;

use App\Services\Monitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Surveillance : bases, planificateur, disque, sauvegarde, e-mails en échec. Alerte une fois par problème et par 6 h. */
class MonitorCheck extends Command
{
    protected $signature = 'monitor:check {--quiet-ok : n’affiche rien si tout va bien}';

    protected $description = 'Vérifie la santé de la plateforme et prévient par e-mail en cas de problème';

    public function handle(): int
    {
        $checks = Monitor::run();
        $bad = array_filter($checks, fn ($c) => !$c['ok']);
        if (!$bad && $this->option('quiet-ok')) {
            return self::SUCCESS;
        }
        $this->table(['Vérification', 'État', 'Détail'], array_map(fn ($k, $c) => [$k, $c['ok'] ? 'OK' : 'PROBLÈME', $c['detail']], array_keys($checks), $checks));

        if ($bad) {
            $key = 'ops:alerted:' . md5(implode(',', array_keys($bad)));
            if (Cache::add($key, true, now()->addHours(6))) {
                $text = "Problème détecté sur " . config('app.url') . " :\n\n" . collect($bad)->map(fn ($c, $k) => "- {$k} : {$c['detail']}")->implode("\n");
                Log::critical('monitor:check', $bad);
                if ($to = config('ops.monitor.alert_email')) {
                    rescue(fn () => Mail::raw($text, fn ($m) => $m->to($to)->subject('[Surveillance] Problème sur la plateforme')), report: true);
                }
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
