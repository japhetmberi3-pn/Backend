<?php

/*
 * SMS aux clients (commande prête, en route, annulée, paiement reçu).
 * SMS_DRIVER : none (aucun envoi), log (écrit dans storage/logs, pour les essais) ou le fournisseur choisi
 * une fois son connecteur ajouté dans app/Services/Sms.
 */
return [
    'driver' => env('SMS_DRIVER', 'none'),
    // Nom d'expéditeur affiché sur le téléphone (11 caractères au plus, à faire valider par le fournisseur).
    'sender' => env('SMS_SENDER', 'PharmaCnct'),
];
