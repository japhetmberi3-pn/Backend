<?php

/*
|--------------------------------------------------------------------------
| PharmaConnect sur le même backend que ShopX, avec SA base de données
|--------------------------------------------------------------------------
|
| Un seul serveur (php artisan serve --port=8001) sert les deux sites.
| Une requête qui porte l'en-tête « X-App: pharmaconnect » (ou ?app=pharmaconnect,
| ou un state OAuth « pharmaconnect:… ») bascule sur cette configuration :
| voir App\Support\AppContext et le middleware UseAppContext.
|
*/

return [
    'database' => env('PHARMA_DB_DATABASE', 'pharmaconnect'),

    'name' => env('PHARMA_APP_NAME', 'PharmaConnect'),

    // Fuseau des dates imprimées sur les reçus PDF.
    'timezone' => env('PHARMA_TIMEZONE', 'Africa/Brazzaville'),

    'frontend_url' => env('PHARMA_FRONTEND_URL', 'http://127.0.0.1:3001'),

    // Certification PharmaConnect : nombre de produits en vente à atteindre.
    'certification_min_products' => (int) env('PHARMA_CERTIFICATION_MIN_PRODUCTS', 50),

    'gmail_return_path' => env('PHARMA_GMAIL_RETURN_PATH', '/admin'),

    'gmail_token_file' => env('PHARMA_GMAIL_TOKEN_FILE', 'gmail-sender-pharma.json'),

    // Application Reverb distincte sur le même serveur Reverb (port 8080) :
    // les canaux privés des deux sites ne se mélangent pas.
    'reverb' => [
        'key' => env('PHARMA_REVERB_APP_KEY'),
        'secret' => env('PHARMA_REVERB_APP_SECRET'),
        'app_id' => env('PHARMA_REVERB_APP_ID'),
    ],
];
