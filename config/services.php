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

        'frontend' => [
        'url' => env('FRONTEND_URL', 'http://127.0.0.1:3000'),
    ],

];
