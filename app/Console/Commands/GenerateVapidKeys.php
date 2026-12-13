<?php

namespace App\Console\Commands;

use App\Services\WebPush;
use Illuminate\Console\Command;

/** Crée les clés VAPID des notifications push et les écrit dans .env (comme key:generate). */
class GenerateVapidKeys extends Command
{
    protected $signature = 'webpush:vapid {--force : Remplacer des clés existantes (les appareils déjà abonnés devront se réabonner)}';

    protected $description = 'Génère les clés VAPID des notifications push et les enregistre dans .env';

    public function handle(): int
    {
        $path = base_path('.env');
        $env = is_file($path) ? file_get_contents($path) : '';
        if (preg_match('/^WEBPUSH_PRIVATE_KEY=.+$/m', $env) && !$this->option('force')) {
            $this->info('Les clés VAPID existent déjà dans .env (option --force pour les remplacer).');

            return self::SUCCESS;
        }

        [$public, $private] = WebPush::generateVapidKeys();
        foreach (['WEBPUSH_PUBLIC_KEY' => $public, 'WEBPUSH_PRIVATE_KEY' => $private] as $name => $value) {
            $env = preg_match("/^{$name}=.*$/m", $env)
                ? preg_replace("/^{$name}=.*$/m", "{$name}={$value}", $env)
                : rtrim($env) . "\n{$name}={$value}\n";
        }
        file_put_contents($path, $env);
        $this->info('Clés VAPID enregistrées dans .env. Redémarrez le backend pour les prendre en compte.');

        return self::SUCCESS;
    }
}
