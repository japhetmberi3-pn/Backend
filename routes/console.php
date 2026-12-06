<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Supprime de la base les tokens Sanctum expirés depuis plus de 24 h.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Renvoie les e-mails de commande restés en attente (Gmail indisponible).
Schedule::command('emails:retry')->everyFifteenMinutes()->withoutOverlapping();

// Même chose pour PharmaConnect (même backend, base « pharmaconnect »).
Schedule::command('emails:retry --app=pharmaconnect')->everyFifteenMinutes()->withoutOverlapping();
