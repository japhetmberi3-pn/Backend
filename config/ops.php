<?php

/** Exploitation : sauvegardes et surveillance. */
return [
    'backup' => [
        // Dossier des sauvegardes : de préférence hors du serveur web, et copié ailleurs (autre disque, autre machine).
        'path' => env('BACKUP_PATH', storage_path('backups')),
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
        'mysqldump' => env('MYSQLDUMP_PATH', 'mysqldump'),
        // Bases sauvegardées (connexions de config/database.php).
        'connections' => ['mysql', 'pharma', 'backoffice'],
        // Fichiers privés (ordonnances, pièces jointes…), relatifs à storage/app.
        'files' => ['private', 'public'],
    ],
    'monitor' => [
        // Adresse prévenue par e-mail quand une vérification échoue (vide = journal seulement).
        'alert_email' => env('MONITOR_ALERT_EMAIL'),
        'min_free_gb' => (float) env('MONITOR_MIN_FREE_GB', 2),
        'backup_max_hours' => (int) env('MONITOR_BACKUP_MAX_HOURS', 30),
    ],
];
