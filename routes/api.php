<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\GmailConnectionController;
use App\Http\Controllers\EmailTrackingController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminModulesController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\SellerDashboardController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ProfileController;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AUTHENTIFICATION
|--------------------------------------------------------------------------
*/

// Santé de la plateforme, pour un service de surveillance externe.
Route::get('/health', \App\Http\Controllers\HealthController::class)->middleware('throttle:60,1');

// Pixel de suivi d'ouverture des e-mails (chargé par la messagerie du destinataire).
Route::get('/emails/{token}/open.gif', [EmailTrackingController::class, 'open'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:120,1')
    ->name('emails.open');

// Limite les tentatives pour bloquer le brute-force des mots de passe.
Route::middleware('throttle:auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);

    // Mot de passe oublié : lien à usage unique par e-mail.
    Route::post('/auth/forgot-password', [\App\Http\Controllers\PasswordResetController::class, 'forgot'])->middleware('throttle:5,1');
    Route::post('/auth/reset-password', [\App\Http\Controllers\PasswordResetController::class, 'reset'])->middleware('throttle:10,1');

    // Espace livreur : lien personnel + code PIN (le compteur d'erreurs bloque aussi l'accès).
    Route::post('/courier/login', [\App\Http\Controllers\CourierAppController::class, 'login'])->middleware('throttle:10,1,courier-login');

    Route::get('/auth/google', [GoogleAuthController::class, 'redirect']);
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback']);

    // Retour Google après connexion du Gmail expéditeur (sécurisé par le "state" chiffré)
    Route::get('/admin/gmail/callback', [GmailConnectionController::class, 'callback']);
});


/*
|--------------------------------------------------------------------------
| PRODUITS PUBLICS
|--------------------------------------------------------------------------
|
| Publiques sur ShopX. Sur PharmaConnect, seules /site et /pages restent
| ouvertes aux visiteurs : le reste exige un compte connecté.
|
*/

// Contenus publiés (pages, FAQ, bandeau) et coordonnées du support : lus aussi par la page de connexion.
Route::get('/site', [\App\Http\Controllers\PublicContentController::class, 'site'])->middleware('throttle:120,1');
Route::get('/pages/{slug}', [\App\Http\Controllers\PublicContentController::class, 'page'])->middleware('throttle:120,1');

// Catalogue, pharmacies, itinéraire : publics sur ShopX, réservés aux comptes connectés sur PharmaConnect.
Route::middleware('pharma.members')->group(function () {
    Route::get('/products/search', [ProductController::class, 'search']);
    Route::get('/products/suggest', [ProductController::class, 'suggest'])->middleware('throttle:120,1');
    Route::get('/products/browse', [ProductController::class, 'browse'])->middleware('throttle:120,1');

    // Pharmacies (liste et fiche).
    Route::get('/shops', [ShopController::class, 'all'])->middleware('throttle:120,1');
    // Pharmacies de garde (maintenant et prochains jours).
    Route::get('/duty', [\App\Http\Controllers\DutyController::class, 'index'])->middleware('throttle:120,1');
    Route::get('/shops/{shop}', [ShopController::class, 'show'])->middleware('throttle:120,1');

    // Itinéraire jusqu'à une pharmacie (OpenStreetMap).
    Route::get('/route', \App\Http\Controllers\RouteController::class)->middleware('throttle:30,1');


    // Liste des fiches pour le sitemap.xml (ShopX).
    Route::get('/seo/sitemap', \App\Http\Controllers\SeoController::class)->middleware('throttle:30,1');
    Route::get('/products/{product}/offers', [ProductController::class, 'offers'])->middleware('throttle:120,1');
    Route::get('/products/{product}', [ProductController::class, 'show']);
});


// Retour sur la plateforme (visiteur ou connecté : le token est lu s'il est envoyé).
Route::post('/feedback', [FeedbackController::class, 'store'])->middleware('throttle:5,1');


/*
|--------------------------------------------------------------------------
| ROUTES PROTÉGÉES
|--------------------------------------------------------------------------
*/

// Reçu PDF ouvert directement dans un onglet (lien signé et temporaire,
// délivré par /orders/{order}/receipt-link : un onglet ne peut pas envoyer le jeton).
Route::get('/receipts/{order}', [OrderController::class, 'signedReceipt'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('orders.receipt.signed');

// Notifications du fournisseur de paiement Mobile Money (signature vérifiée dans le contrôleur).
Route::post('/payments/webhook', [\App\Http\Controllers\PaymentController::class, 'webhook'])->middleware('throttle:300,1');

Route::middleware(['auth:sanctum', 'last.seen'])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | DÉCONNEXION
    |--------------------------------------------------------------------------
    */

    Route::post('/logout', [AuthController::class, 'logout']);


    /*
    |--------------------------------------------------------------------------
    | PROFIL
    |--------------------------------------------------------------------------
    */

    // Modifier la photo de profil
    Route::post(
        '/profile/photo',
        [ProfileController::class, 'updatePhoto']
    );

    // Supprimer la photo de profil
    Route::delete(
        '/profile/photo',
        [ProfileController::class, 'deletePhoto']
    );

    // Changer son mot de passe
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:6,1');

    // Historique personnel (recherches, consultations, commandes), effacé après 30 jours.
    Route::get('/history', [\App\Http\Controllers\UserHistoryController::class, 'index']);
    Route::post('/history', [\App\Http\Controllers\UserHistoryController::class, 'store'])->middleware('throttle:120,1');
    Route::delete('/history', [\App\Http\Controllers\UserHistoryController::class, 'clear'])->middleware('throttle:30,1');
    Route::delete('/history/{id}', [\App\Http\Controllers\UserHistoryController::class, 'destroy'])->whereNumber('id')->middleware('throttle:120,1');

    // Notifications sur l'appareil (Web Push)
    Route::get('/push/key', [\App\Http\Controllers\PushSubscriptionController::class, 'key']);
    Route::post('/push/subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'store'])->middleware('throttle:20,1');
    Route::delete('/push/subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'destroy'])->middleware('throttle:20,1');
    Route::post('/push/test', [\App\Http\Controllers\PushSubscriptionController::class, 'test'])->middleware('throttle:5,1');


    /*
    |--------------------------------------------------------------------------
    | PRODUITS
    |--------------------------------------------------------------------------
    */

    Route::get('/products', [ProductController::class, 'index']);


    /*
    |--------------------------------------------------------------------------
    | ADMIN - GESTION DES PRODUITS
    |--------------------------------------------------------------------------
    */

    Route::middleware('admin')->group(function () {

        /*
        |--------------------------------------------------------------------------
        | DASHBOARD ADMIN
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/admin/dashboard',
            [AdminDashboardController::class, 'dashboard']
        )->middleware('admin:admin');

        // Gmail expéditeur des e-mails de commande (admin uniquement)
        Route::middleware('admin:admin')->group(function () {
            Route::get('/admin/gmail', [GmailConnectionController::class, 'status']);
            Route::get('/admin/gmail/connect', [GmailConnectionController::class, 'connectUrl']);

            // Suivi des e-mails : envoyés / non envoyés, ouverts / non ouverts
            Route::get('/admin/emails', [EmailTrackingController::class, 'index']);

            // Journal d'activité
            Route::get('/admin/logs', [ActivityLogController::class, 'index']);

            // Journal d'audit : qui a fait quoi, quand, sur quel élément
            Route::get('/admin/audit', [AuditLogController::class, 'index']);
            Route::get('/admin/audit/export', [AuditLogController::class, 'export']);

            // Retours des utilisateurs
            Route::get('/admin/feedback', [FeedbackController::class, 'index']);
            Route::patch('/admin/feedback/{feedback}', [FeedbackController::class, 'update']);

            // Modules du back-office
            Route::get('/admin/orders', [AdminModulesController::class, 'orders']);
            Route::patch('/admin/orders/{order}/payment', [AdminModulesController::class, 'updateOrderPayment']);
            Route::get('/admin/products', [AdminModulesController::class, 'products']);
            Route::get('/admin/shops', [AdminModulesController::class, 'shops']);
            Route::get('/admin/users', [AdminModulesController::class, 'users']);

            // Modes de paiement (activer / désactiver)
            Route::get('/admin/payment-methods', [PaymentMethodController::class, 'index']);
            Route::patch('/admin/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update']);
        });


        /*
        |--------------------------------------------------------------------------
        | GESTION DES PRODUITS
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/products',
            [ProductController::class, 'store']
        );

        Route::put(
            '/products/{product}',
            [ProductController::class, 'update']
        );

        Route::delete(
            '/products/{product}',
            [ProductController::class, 'destroy']
        );

        // Photo du produit (multipart : champ « image »)
        Route::post('/products/{product}/image', [\App\Http\Controllers\ProductImageController::class, 'store'])->middleware('throttle:30,1');
        Route::delete('/products/{product}/image', [\App\Http\Controllers\ProductImageController::class, 'destroy']);
    });


    /*
    |--------------------------------------------------------------------------
    | DASHBOARD VENDEUR
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/seller/dashboard',
        [SellerDashboardController::class, 'dashboard']
    );


    /*
    |--------------------------------------------------------------------------
    | AVIS ET ÉVALUATIONS
    |--------------------------------------------------------------------------
    */

    // Voir les avis d'un produit
    Route::get(
        '/products/{product}/reviews',
        [ReviewController::class, 'index']
    );

    // Ajouter un avis à un produit
    Route::post(
        '/products/{product}/reviews',
        [ReviewController::class, 'store']
    );

    // Avis selon le rôle (mes avis / avis sur ma pharmacie / tous) et suppression
    Route::get('/reviews', [ReviewController::class, 'mine']);
    Route::delete('/reviews/{review}', [ReviewController::class, 'destroy']);

    // Mes retours sur la plateforme
    Route::get('/feedback/mine', [FeedbackController::class, 'mine']);


    /*
    |--------------------------------------------------------------------------
    | COMMANDES
    |--------------------------------------------------------------------------
    */

    // Modes de paiement proposés au client
    Route::get(
        '/payment-methods',
        [PaymentMethodController::class, 'available']
    );

    // Services de livraison proposés à la commande (nom, logo, délai, prix).
    Route::get('/delivery-methods', [\App\Http\Controllers\DeliveryMethodController::class, 'available']);

    Route::post(
        '/orders',
        [OrderController::class, 'store']
    );

    Route::get(
        '/orders',
        [OrderController::class, 'index']
    );

    Route::get(
        '/orders/{order}',
        [OrderController::class, 'show']
    );

    // Reçu PDF (mPDF)
    Route::get(
        '/orders/{order}/receipt',
        [OrderController::class, 'receipt']
    );

    // Aperçu du modèle de reçu, avant impression
    Route::get(
        '/orders/{order}/receipt-preview',
        [OrderController::class, 'receiptPreview']
    );

    // Lien signé (5 min) pour ouvrir ce PDF dans un nouvel onglet, comme Eduverse
    Route::get(
        '/orders/{order}/receipt-link',
        [OrderController::class, 'receiptLink']
    );

    Route::patch(
        '/orders/{order}/status',
        [OrderController::class, 'updateStatus']
    );

    // Paiement Mobile Money de sa commande, puis suivi pendant la validation sur le téléphone.
    Route::post('/orders/{order}/pay', [\App\Http\Controllers\PaymentController::class, 'pay'])->middleware('throttle:10,1');
    Route::get('/orders/{order}/payment', [\App\Http\Controllers\PaymentController::class, 'status'])->middleware('throttle:120,1');
    Route::post('/orders/{order}/payment/simulate', [\App\Http\Controllers\PaymentController::class, 'simulate'])->middleware('throttle:20,1');

    Route::post('/promo-codes/check', [\App\Http\Controllers\PromoCodeController::class, 'check'])->middleware('throttle:20,1');

    // Ordonnance jointe à la commande (donnée de santé : lue par le client, la pharmacie et l'administration).
    Route::post('/orders/{order}/prescription', [\App\Http\Controllers\PrescriptionController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/orders/{order}/prescription', [\App\Http\Controllers\PrescriptionController::class, 'show'])->middleware('throttle:60,1');
    Route::patch('/orders/{order}/prescription', [\App\Http\Controllers\PrescriptionController::class, 'review'])->middleware('throttle:30,1');


    /*
    |--------------------------------------------------------------------------
    | NOTIFICATIONS
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/notifications',
        [NotificationController::class, 'index']
    );

    // Réglages des alertes sur l'appareil, par catégorie.
    Route::get('/notifications/preferences', [NotificationController::class, 'preferences']);
    Route::put('/notifications/preferences', [NotificationController::class, 'updatePreferences'])->middleware('throttle:30,1');

    Route::patch(
        '/notifications/{id}/read',
        [NotificationController::class, 'markAsRead']
    );

    Route::patch(
        '/notifications/read-all',
        [NotificationController::class, 'markAllAsRead']
    );

    Route::delete('/notifications', [NotificationController::class, 'destroyAll']);

    Route::delete(
        '/notifications/{id}',
        [NotificationController::class, 'destroy']
    );


    /*
    |--------------------------------------------------------------------------
    | CONVERSATIONS
    |--------------------------------------------------------------------------
    */

    // Liste des administrateurs disponibles
    Route::get(
        '/admins',
        [ConversationController::class, 'admins']
    );

    // Liste des vendeurs disponibles
    Route::get(
        '/sellers',
        [ConversationController::class, 'sellers']
    );

    // Liste des clients (vendeurs et admins uniquement)
    Route::get(
        '/clients',
        [ConversationController::class, 'clients']
    );

    // Liste des conversations
    Route::get(
        '/conversations',
        [ConversationController::class, 'index']
    );

    // Créer une conversation
    Route::post(
        '/conversations',
        [ConversationController::class, 'store']
    );

    // Afficher une conversation
    Route::get(
        '/conversations/{conversation}',
        [ConversationController::class, 'show']
    );

    // Marquer toute une conversation comme lue
    Route::patch(
        '/conversations/{conversation}/read',
        [MessageController::class, 'markConversationAsRead']
    );

    // Supprimer toute une conversation
    Route::delete(
        '/conversations/{conversation}',
        [ConversationController::class, 'destroy']
    );


    /*
    |--------------------------------------------------------------------------
    | MESSAGES
    |--------------------------------------------------------------------------
    */

    // Liste des messages
    Route::get(
        '/conversations/{conversation}/messages',
        [MessageController::class, 'index']
    );

    // Envoyer un message
    Route::post(
        '/conversations/{conversation}/messages',
        [MessageController::class, 'store']
    );

    // Pièce jointe d'un message (participants seulement)
    Route::get(
        '/messages/{message}/attachment',
        [MessageController::class, 'attachment']
    )->middleware('throttle:120,1');

    // Marquer un message comme lu
    Route::patch(
        '/messages/{message}/read',
        [MessageController::class, 'markAsRead']
    );

    // Supprimer un message
    Route::delete(
        '/messages/{message}',
        [MessageController::class, 'destroy']
    );


    /*
    |--------------------------------------------------------------------------
    | PANIER
    |--------------------------------------------------------------------------
    */

    // Voir mon panier
    Route::get(
        '/cart',
        [CartController::class, 'index']
    );

    // Ajouter au panier
    Route::post(
        '/cart',
        [CartController::class, 'store']
    );

    // Modifier une quantité
    Route::patch(
        '/cart/items/{item}',
        [CartController::class, 'update']
    );

    // Supprimer un article
    Route::delete(
        '/cart/items/{item}',
        [CartController::class, 'destroy']
    );


    /*
    |--------------------------------------------------------------------------
    | BOUTIQUES
    |--------------------------------------------------------------------------
    */

    // Voir ma boutique
    Route::get(
        '/shop',
        [ShopController::class, 'index']
    );

    // Abonnement de ma pharmacie (attribué à la certification, géré par MUZAYA) : consultation.
    Route::get('/shop/subscription', [\App\Http\Controllers\ShopSubscriptionController::class, 'show']);

    // Assistance : mes demandes au support PharmaConnect.
    Route::get('/support/tickets', [\App\Http\Controllers\SupportTicketController::class, 'index']);
    Route::post('/support/tickets', [\App\Http\Controllers\SupportTicketController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/support/tickets/{ticket}', [\App\Http\Controllers\SupportTicketController::class, 'show'])->whereNumber('ticket');
    Route::post('/support/tickets/{ticket}/reply', [\App\Http\Controllers\SupportTicketController::class, 'reply'])->whereNumber('ticket')->middleware('throttle:30,1');

    // Historique de ma pharmacie : ventes, commandes, stock et caisse (consultation et export).
    Route::get('/shop/history', [\App\Http\Controllers\ShopHistoryController::class, 'index'])->middleware('throttle:60,1');

    // Livraisons à domicile et transporteurs de ma pharmacie.
    Route::controller(\App\Http\Controllers\ShopDeliveryController::class)->prefix('shop')->group(function () {
        Route::get('/deliveries', 'index');
        Route::get('/deliveries/{order}', 'show')->whereNumber('order');
        Route::post('/deliveries/{order}/assign', 'assign')->whereNumber('order');
        Route::post('/deliveries/{order}/depart', 'depart')->whereNumber('order');
        Route::post('/deliveries/{order}/deliver', 'deliver')->whereNumber('order')->middleware('throttle:20,1,shop-deliver');
        Route::post('/deliveries/{order}/fail', 'fail')->whereNumber('order');
        Route::get('/couriers', 'couriers');
        Route::post('/couriers', 'storeCourier')->middleware('throttle:30,1,shop-couriers');
        Route::get('/couriers/{courier}', 'showCourier')->whereNumber('courier');
        Route::patch('/couriers/{courier}', 'updateCourier')->whereNumber('courier');
        Route::delete('/couriers/{courier}', 'destroyCourier')->whereNumber('courier');
        Route::post('/couriers/{courier}/settle', 'settleCourier')->whereNumber('courier');
        Route::post('/couriers/{courier}/access', 'createAccess')->whereNumber('courier')->middleware('throttle:20,1,shop-courier-access');
        Route::delete('/couriers/{courier}/access', 'revokeAccess')->whereNumber('courier');
    });

    // Caisse et vente au comptoir de ma pharmacie (§10).
    Route::prefix('shop/cash')->controller(\App\Http\Controllers\ShopCashController::class)->group(function () {
        Route::get('/', 'state');
        Route::get('/products', 'products');
        Route::post('/open', 'open');
        Route::post('/close', 'close');
        Route::post('/movements', 'movement');
        Route::post('/sales', 'sell')->middleware('throttle:120,1');
        Route::get('/sales', 'sales');
        Route::get('/sales/{sale}', 'showSale')->whereNumber('sale');
        Route::post('/sales/{sale}/cancel', 'cancel')->whereNumber('sale');
        Route::get('/sales/{sale}/receipt', 'receipt')->whereNumber('sale');
        Route::get('/sessions', 'sessions');
        Route::get('/report', 'report');
    });

    // Comptabilité de ma pharmacie (recettes de la caisse et des commandes, dépenses, exports, paramètres).
    Route::prefix('shop/accounting')->controller(\App\Http\Controllers\ShopAccountingController::class)->group(function () {
        Route::get('/summary', 'summary');
        Route::get('/journal', 'journal')->middleware('throttle:30,1');
        Route::get('/result.pdf', 'resultPdf')->middleware('throttle:30,1');
        Route::get('/expenses', 'expenses');
        Route::post('/expenses', 'storeExpense')->middleware('throttle:60,1');
        Route::post('/expenses/{expense}/cancel', 'cancelExpense')->whereNumber('expense');
        Route::get('/settings', 'settings');
        Route::patch('/settings', 'updateSettings');
        Route::post('/categories', 'storeCategory');
        Route::patch('/categories/{category}', 'updateCategory')->whereNumber('category');
        Route::post('/accounts', 'storeAccount');
        Route::patch('/accounts/{account}', 'updateAccount')->whereNumber('account');
    });

    // Placer ma pharmacie sur la carte
    Route::patch('/shop/location', [ShopController::class, 'updateLocation'])->middleware('throttle:30,1');
    Route::get('/geocode', \App\Http\Controllers\GeocodeController::class)->middleware('throttle:20,1');

    // Créer ma boutique
    Route::post(
        '/shop',
        [ShopController::class, 'store']
    );

});


/*
|--------------------------------------------------------------------------
| UTILISATEUR CONNECTÉ
|--------------------------------------------------------------------------
*/

// Espace livreur connecté (en-tête X-Courier-Token, vérifié par CourierAppController).
Route::prefix('courier')->controller(\App\Http\Controllers\CourierAppController::class)->middleware('throttle:60,1,courier')->group(function () {
    Route::get('/me', 'me');
    Route::post('/push', 'subscribePush');
    Route::delete('/push', 'unsubscribePush');
    Route::post('/logout', 'logout');
    Route::post('/deliveries/{order}/depart', 'depart')->whereNumber('order');
    Route::post('/deliveries/{order}/deliver', 'deliver')->whereNumber('order')->middleware('throttle:10,1,courier-deliver');
    Route::post('/deliveries/{order}/fail', 'fail')->whereNumber('order');
});

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {

    return response()->json([
        'user' => $request->user(),
    ]);
});
