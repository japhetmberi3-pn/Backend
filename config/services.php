<?php

return [

    // Notifications push sur les appareils (Web Push, clés VAPID : php artisan webpush:vapid).
    'webpush' => [
        'public_key' => env('WEBPUSH_PUBLIC_KEY'),
        'private_key' => env('WEBPUSH_PRIVATE_KEY'),
        'subject' => env('WEBPUSH_SUBJECT', 'mailto:support@pharmaconnect.cg'),
    ],


    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
        // Retour OAuth pour connecter le Gmail expéditeur des e-mails
        // (par défaut la même URI que la connexion Google, déjà autorisée dans la console)
        'gmail_redirect' => env('GMAIL_REDIRECT_URI', env('GOOGLE_REDIRECT_URI')),
        // Page du front où revenir après la connexion du Gmail expéditeur
        // (ShopX : /Admin ; PharmaConnect : /admin).
        'gmail_return_path' => env('GMAIL_RETURN_PATH', '/Admin'),
        // Fichier (storage/app/private) du compte Gmail expéditeur
        'gmail_token_file' => env('GMAIL_TOKEN_FILE', 'gmail-sender.json'),
    ],

    // Téléphonie (Ringover). Clés lues côté serveur uniquement.
    'ringover' => [
        'key' => env('RINGOVER_API_KEY'),
        'url' => env('RINGOVER_API_URL', 'https://public-api.ringover.com/v2'),
        // Clé de signature des webhooks (tableau de bord Ringover → Développeur → Webhooks).
        'webhook_key' => env('RINGOVER_WEBHOOK_KEY'),
        // Adresse exacte déclarée chez Ringover : elle fait partie de la signature.
        'webhook_url' => env('RINGOVER_WEBHOOK_URL'),
        'tolerance' => (int) env('RINGOVER_WEBHOOK_TOLERANCE', 3600),
        // Poste qui sonne lors d'un appel en un clic : ALL, APP, WEB, SIP, MOB ou EXT.
        'device' => env('RINGOVER_DEVICE', 'ALL'),
    ],

    // Standard téléphonique de l'entreprise (3CX, Yeastar, FreePBX…) relié aux lignes MTN / Airtel.
    'pbx' => [
        // Jeton partagé : le standard l'envoie dans l'en-tête X-Pbx-Token (ou ?token= s'il ne sait pas faire mieux).
        'token' => env('PBX_WEBHOOK_TOKEN'),
        // Facultatif : adresse d'appel en un clic du standard, avec {extension} et {number} (+242…) ou {national} (06…).
        'dial_url' => env('PBX_DIAL_URL'),
        'dial_method' => env('PBX_DIAL_METHOD', 'GET'),
    ],

        'frontend' => [
        'url' => env('FRONTEND_URL', 'http://127.0.0.1:3000'),
    ],

];
