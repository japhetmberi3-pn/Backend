<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Supprime de la base les tokens Sanctum expirés depuis plus de 24 h.
Schedule::command('tokens:prune --hours=24')->daily();
Schedule::command('tokens:prune --app=pharmaconnect --hours=24')->dailyAt('00:10');

// Renvoie les e-mails de commande restés en attente (Gmail indisponible).
Schedule::command('emails:retry')->everyFifteenMinutes()->withoutOverlapping();

// Même chose pour PharmaConnect (même backend, base « pharmaconnect »).
Schedule::command('emails:retry --app=pharmaconnect')->everyFifteenMinutes()->withoutOverlapping();

// État du stock : 24 h après une baisse, rapport à la pharmacie (notification + e-mail).
// Vérifié toutes les heures pour partir au plus tard une heure après l'échéance.
Schedule::command('stock:report --app=pharmaconnect')->hourly()->withoutOverlapping();

// Réservations non confirmées après 48 h : annulées, stock libéré (cahier des charges §11).
Schedule::command('reservations:expire --app=pharmaconnect')->everyFifteenMinutes()->withoutOverlapping();

// Certification PharmaConnect (50 produits en vente) : contrôle quotidien.
Schedule::command('certifications:refresh')->dailyAt('03:00');

// Abonnements à échéance dépassée : expirés (cahier des charges §13).
Schedule::command('subscriptions:expire')->dailyAt('00:30');
Schedule::command('subscriptions:remind')->dailyAt('08:00');

// Historique personnel : suppression automatique après 30 jours.
Schedule::command('history:purge')->dailyAt('02:30');
Schedule::command('history:purge --app=pharmaconnect')->dailyAt('02:40');
