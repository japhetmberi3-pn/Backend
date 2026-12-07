<?php

/*
 * Back-office PharmaConnect (MUZAYA) : même backend, sa propre base pour les comptes
 * de l'équipe (staff_users), les rôles / permissions et les journaux du back-office.
 * Les données administrées (pharmacies, utilisateurs, produits, commandes) restent
 * dans la base PharmaConnect.
 */
return [
    'database' => env('BACKOFFICE_DB_DATABASE', 'pharmaconnect_backoffice'),

    'name' => env('BACKOFFICE_APP_NAME', 'PharmaConnect Admin'),

    'frontend_url' => env('BACKOFFICE_FRONTEND_URL', 'http://127.0.0.1:3002'),

    // Expiration des sessions (jeton Sanctum), en minutes.
    'session_minutes' => (int) env('BACKOFFICE_SESSION_MINUTES', 480),

    // Tentatives de connexion avant blocage temporaire (par e-mail + IP, 15 minutes).
    'max_login_attempts' => 5,
];
