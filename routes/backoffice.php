<?php

use App\Http\Controllers\Backoffice\AdminController;
use App\Http\Controllers\Backoffice\DeliveryController;
use App\Http\Controllers\Backoffice\AuditController;
use App\Http\Controllers\Backoffice\AuthController;
use App\Http\Controllers\Backoffice\DashboardController;
use App\Http\Controllers\Backoffice\OrderController;
use App\Http\Controllers\Backoffice\PharmacyController;
use App\Http\Controllers\Backoffice\ProductController;
use App\Http\Controllers\Backoffice\RoleController;
use App\Http\Controllers\Backoffice\SubscriptionController;
use App\Http\Controllers\Backoffice\UserController;
use App\Http\Controllers\Backoffice\Officine;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API du back-office PharmaConnect (préfixe /api/backoffice)
|--------------------------------------------------------------------------
| Requêtes envoyées avec l'en-tête X-App: pharmaconnect-admin. Chaque module
| est protégé par une permission (middleware « backoffice:<permission> »).
*/

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1');
Route::post('/login/two-factor', [AuthController::class, 'twoFactor'])->middleware('throttle:10,1,bo-2fa');
Route::post('/forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:5,1,bo-forgot');
Route::post('/reset-password', [AuthController::class, 'reset'])->middleware('throttle:10,1,bo-reset');

// Événements d'appel envoyés par Ringover : signature vérifiée dans le contrôleur, pas de session.
Route::post('/webhooks/ringover', \App\Http\Controllers\Backoffice\RingoverWebhookController::class)->middleware('throttle:600,1,ringover-webhook');
// Standard téléphonique de l'entreprise : jeton vérifié dans le contrôleur. GET pour les standards qui ne savent qu'appeler une adresse.
Route::match(['get', 'post'], '/webhooks/pbx', [\App\Http\Controllers\Backoffice\PbxWebhookController::class, 'event'])->middleware('throttle:600,1,pbx-webhook');
Route::get('/webhooks/pbx/lookup', [\App\Http\Controllers\Backoffice\PbxWebhookController::class, 'lookup'])->middleware('throttle:600,1,pbx-lookup');

Route::middleware(['auth:sanctum', 'backoffice'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/me/password', [AuthController::class, 'password'])->middleware('throttle:10,1');
    Route::controller(\App\Http\Controllers\Backoffice\TwoFactorController::class)->prefix('/me/two-factor')->middleware('throttle:15,1,bo-2fa-setup')->group(function () {
        Route::get('/', 'show');
        Route::post('/setup', 'setup');
        Route::post('/confirm', 'confirm');
        Route::post('/recovery-codes', 'recoveryCodes');
        Route::delete('/', 'destroy');
    });

    // Cloche et alertes sur l'appareil du membre connecté.
    Route::prefix('/me')->controller(\App\Http\Controllers\Backoffice\StaffNotificationController::class)->group(function () {
        Route::get('/notifications', 'index');
        Route::get('/notifications/preferences', 'preferences');
        Route::put('/notifications/preferences', 'updatePreferences')->middleware('throttle:30,1');
        Route::post('/notifications/read-all', 'readAll');
        Route::patch('/notifications/{id}/read', 'read')->whereNumber('id');
        Route::delete('/notifications/{id}', 'destroy')->whereNumber('id');
        Route::get('/push/key', 'key');
        Route::post('/push/subscribe', 'subscribe')->middleware('throttle:20,1');
        Route::delete('/push/subscribe', 'unsubscribe');
        Route::post('/push/test', 'test')->middleware('throttle:6,1');
    });

    Route::get('/dashboard', DashboardController::class)->middleware('backoffice:dashboard.view');

    // Recherche d'adresse (OpenStreetMap) pour placer une pharmacie sur la carte.
    Route::get('/geocode', \App\Http\Controllers\GeocodeController::class)->middleware('throttle:20,1');

    // Pharmacies de garde (§14) : calendrier, publication sur le site.
    Route::middleware('backoffice:promo.manage')->group(function () {
        Route::get('/promo-codes', [\App\Http\Controllers\Backoffice\PromoCodeController::class, 'index']);
        Route::post('/promo-codes', [\App\Http\Controllers\Backoffice\PromoCodeController::class, 'store']);
        Route::patch('/promo-codes/{promoCode}', [\App\Http\Controllers\Backoffice\PromoCodeController::class, 'update']);
        Route::delete('/promo-codes/{promoCode}', [\App\Http\Controllers\Backoffice\PromoCodeController::class, 'destroy']);
    });

    Route::middleware('backoffice:duty.manage')->group(function () {
        Route::get('/duty', [\App\Http\Controllers\Backoffice\DutyController::class, 'index']);
        Route::post('/duty', [\App\Http\Controllers\Backoffice\DutyController::class, 'store']);
        Route::patch('/duty/{shift}', [\App\Http\Controllers\Backoffice\DutyController::class, 'update']);
        Route::delete('/duty/{shift}', [\App\Http\Controllers\Backoffice\DutyController::class, 'destroy']);
    });

    Route::middleware('backoffice:pharmacies.view')->group(function () {
        // Gestion des stocks : état du stock de toutes les pharmacies (consultation).
        Route::get('/stock', [\App\Http\Controllers\Backoffice\StockOverviewController::class, 'index']);
        Route::get('/pharmacies', [PharmacyController::class, 'index']);
        Route::get('/pharmacies/{shop}', [PharmacyController::class, 'show']);
    });
    Route::post('/pharmacies', [PharmacyController::class, 'store'])->middleware('backoffice:pharmacies.validate');
    Route::post('/pharmacies/{shop}/verify', [PharmacyController::class, 'verify'])->middleware('backoffice:pharmacies.validate');
    Route::post('/pharmacies/{shop}/suspend', [PharmacyController::class, 'suspend'])->middleware('backoffice:pharmacies.suspend');
    Route::post('/pharmacies/{shop}/reactivate', [PharmacyController::class, 'reactivate'])->middleware('backoffice:pharmacies.suspend');
    Route::patch('/pharmacies/{shop}', [PharmacyController::class, 'update'])->middleware('backoffice:pharmacies.edit');
    Route::patch('/pharmacies/{shop}/location', [PharmacyController::class, 'location'])->middleware('backoffice:pharmacies.edit');
    Route::post('/pharmacies/{shop}/owner', [PharmacyController::class, 'appointOwner'])->middleware('backoffice:pharmacies.edit');

    Route::middleware('backoffice:users.view')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::get('/users/{user}', [UserController::class, 'show']);
    });
    Route::post('/users/{user}/suspend', [UserController::class, 'suspend'])->middleware('backoffice:users.suspend');
    Route::post('/users/{user}/reactivate', [UserController::class, 'reactivate'])->middleware('backoffice:users.suspend');

    Route::middleware('backoffice:products.view')->group(function () {
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{product}', [ProductController::class, 'show']);
    });
    Route::middleware('backoffice:products.manage')->group(function () {
        Route::post('/products', [ProductController::class, 'store']);
        Route::patch('/products/{product}', [ProductController::class, 'update']);
        Route::post('/products/{product}/archive', [ProductController::class, 'archive']);
    });

    Route::middleware('backoffice:orders.view')->group(function () {
        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/orders/{order}', [OrderController::class, 'show']);
    });
    Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus'])->middleware('backoffice:orders.manage');

    // Livraisons à domicile (toutes les pharmacies).
    Route::get('/deliveries', [DeliveryController::class, 'index'])->middleware('backoffice:orders.view');
    Route::get('/deliveries/{order}', [DeliveryController::class, 'show'])->whereNumber('order')->middleware('backoffice:orders.view');
    Route::get('/couriers', [DeliveryController::class, 'couriers'])->middleware('backoffice:orders.view');
    Route::get('/delivery-methods', [\App\Http\Controllers\DeliveryMethodController::class, 'index'])->middleware('backoffice:orders.view');
    Route::get('/couriers/{courier}', [DeliveryController::class, 'showCourier'])->whereNumber('courier')->middleware('backoffice:orders.view');
    Route::middleware('backoffice:deliveries.manage')->group(function () {
        Route::post('/deliveries/{order}/assign', [DeliveryController::class, 'assign'])->whereNumber('order');
        Route::post('/deliveries/{order}/depart', [DeliveryController::class, 'depart'])->whereNumber('order');
        Route::post('/deliveries/{order}/deliver', [DeliveryController::class, 'deliver'])->whereNumber('order')->middleware('throttle:20,1,bo-deliver');
        Route::post('/deliveries/{order}/fail', [DeliveryController::class, 'fail'])->whereNumber('order');
        Route::post('/couriers', [DeliveryController::class, 'storeCourier']);
        Route::post('/delivery-methods', [\App\Http\Controllers\DeliveryMethodController::class, 'store']);
        Route::patch('/delivery-methods/{method}', [\App\Http\Controllers\DeliveryMethodController::class, 'update'])->whereNumber('method');
        Route::delete('/delivery-methods/{method}', [\App\Http\Controllers\DeliveryMethodController::class, 'destroy'])->whereNumber('method');
        Route::post('/delivery-methods/{method}/logo', [\App\Http\Controllers\DeliveryMethodController::class, 'logo'])->whereNumber('method')->middleware('throttle:20,1,bo-delivery-logo');
        Route::patch('/couriers/{courier}', [DeliveryController::class, 'updateCourier'])->whereNumber('courier');
        Route::delete('/couriers/{courier}', [DeliveryController::class, 'destroyCourier'])->whereNumber('courier');
        Route::post('/couriers/{courier}/settle', [DeliveryController::class, 'settleCourier'])->whereNumber('courier');
        Route::post('/couriers/{courier}/access', [DeliveryController::class, 'createAccess'])->whereNumber('courier')->middleware('throttle:20,1,bo-courier-access');
        Route::delete('/couriers/{courier}/access', [DeliveryController::class, 'revokeAccess'])->whereNumber('courier');
    });
    Route::get('/reservations', [OrderController::class, 'reservations'])->middleware('backoffice:reservations.view');
    Route::patch('/reservations/{order}/status', [OrderController::class, 'updateStatus'])->middleware('backoffice:reservations.manage');

    Route::get('/audit', [AuditController::class, 'index'])->middleware('backoffice:audit.view');

    // Support : tickets d'assistance et retours du site.
    Route::middleware('backoffice:support.view')->group(function () {
        Route::get('/support', [\App\Http\Controllers\Backoffice\SupportController::class, 'index']);
        Route::get('/support/{ticket}', [\App\Http\Controllers\Backoffice\SupportController::class, 'show'])->whereNumber('ticket');
        Route::get('/support-feedback', [\App\Http\Controllers\Backoffice\SupportController::class, 'feedback']);
    });
    Route::middleware('backoffice:support.manage')->group(function () {
        Route::post('/support/{ticket}/reply', [\App\Http\Controllers\Backoffice\SupportController::class, 'reply'])->whereNumber('ticket');
        Route::patch('/support/{ticket}', [\App\Http\Controllers\Backoffice\SupportController::class, 'update'])->whereNumber('ticket');
        Route::patch('/support-feedback/{feedback}', [\App\Http\Controllers\Backoffice\SupportController::class, 'updateFeedback'])->whereNumber('feedback');
    });

    // CRM commercial : prospects, partenaires, relances (chacun ses fiches, sauf « crm.supervise »).
    Route::prefix('crm')->controller(\App\Http\Controllers\Backoffice\CrmController::class)->group(function () {
        Route::middleware('backoffice:crm.view')->group(function () {
            Route::get('/options', 'options');
            Route::get('/pipeline', 'pipeline');
            Route::get('/stats', 'stats');
            Route::get('/followups', 'followups');
            Route::get('/accounts', 'index');
            Route::get('/accounts/{account}', 'show')->whereNumber('account');
            Route::get('/accounts/export', 'export')->middleware('throttle:10,1,bo-crm-export');
        });
        Route::middleware('backoffice:crm.manage')->group(function () {
            Route::post('/accounts', 'store');
            Route::patch('/accounts/{account}', 'update')->whereNumber('account');
            Route::post('/accounts/{account}/stage', 'stage')->whereNumber('account');
            Route::post('/accounts/{account}/activities', 'storeActivity')->whereNumber('account');
            Route::post('/accounts/{account}/whatsapp', 'whatsapp')->whereNumber('account')->middleware('throttle:60,1,bo-crm-whatsapp');
            Route::post('/accounts/{account}/followups', 'storeFollowup')->whereNumber('account');
            Route::patch('/followups/{followup}', 'updateFollowup')->whereNumber('followup');
            Route::post('/followups/{followup}/complete', 'completeFollowup')->whereNumber('followup');
        });
        Route::middleware('backoffice:crm.supervise')->group(function () {
            Route::post('/accounts/{account}/assign', 'assign')->whereNumber('account');
            Route::post('/accounts/{account}/archive', 'archive')->whereNumber('account');
            Route::post('/import-pharmacies', 'importShops')->middleware('throttle:10,1,bo-crm-import');
            Route::post('/import/preview', 'importPreview')->middleware('throttle:30,1,bo-crm-file');
            Route::post('/import', 'import')->middleware('throttle:10,1,bo-crm-file-import');
        });
    });

    // Téléphonie Ringover : journal, appel entrant, comptes rendus, configuration.
    Route::controller(\App\Http\Controllers\Backoffice\CallController::class)->group(function () {
        Route::middleware('backoffice:calls.use')->prefix('calls')->group(function () {
            Route::get('/', 'index');
            Route::get('/live', 'live');
            Route::post('/dial', 'dial')->middleware('throttle:20,1,bo-dial');
            Route::get('/{call}', 'show')->whereNumber('call');
            Route::post('/{call}/report', 'report')->whereNumber('call');
            Route::post('/{call}/link', 'link')->whereNumber('call')->middleware('backoffice:crm.manage');
            Route::post('/{call}/handled', 'handled')->whereNumber('call');
            Route::post('/{call}/ticket', 'ticket')->whereNumber('call')->middleware('backoffice:support.manage');
        });
        Route::middleware('backoffice:calls.configure')->prefix('telephony')->group(function () {
            Route::get('/', 'configuration');
            Route::post('/sync-users', 'syncUsers')->middleware('throttle:10,1,bo-ringover-sync');
            Route::patch('/users/{staff}', 'updateUser');
        });
    });

    // Notifications : annonces aux pharmacies et utilisateurs.
    Route::middleware('backoffice:notifications.send')->group(function () {
        Route::get('/broadcasts', [\App\Http\Controllers\Backoffice\BroadcastController::class, 'index']);
        Route::post('/broadcasts/preview', [\App\Http\Controllers\Backoffice\BroadcastController::class, 'preview']);
        Route::post('/broadcasts', [\App\Http\Controllers\Backoffice\BroadcastController::class, 'store'])->middleware('throttle:10,1');
    });

    // Contenus du site.
    Route::middleware('backoffice:contents.manage')->group(function () {
        Route::get('/contents', [\App\Http\Controllers\Backoffice\ContentController::class, 'index']);
        Route::post('/contents', [\App\Http\Controllers\Backoffice\ContentController::class, 'store']);
        Route::patch('/contents/{content}', [\App\Http\Controllers\Backoffice\ContentController::class, 'update'])->whereNumber('content');
        Route::delete('/contents/{content}', [\App\Http\Controllers\Backoffice\ContentController::class, 'destroy'])->whereNumber('content');
        Route::post('/contents/{content}/image', [\App\Http\Controllers\Backoffice\ContentController::class, 'storeImage'])->whereNumber('content');
    });

    // Rapports (consultation, export CSV / PDF).
    Route::middleware('backoffice:reports.view')->group(function () {
        Route::get('/reports', [\App\Http\Controllers\Backoffice\ReportController::class, 'types']);
        Route::get('/reports/{type}', [\App\Http\Controllers\Backoffice\ReportController::class, 'show'])->middleware('throttle:30,1');
    });

    // Comptabilité consolidée des officines (consultation, export CSV).
    Route::middleware('backoffice:accounting.view')->group(function () {
        Route::get('/accounting', [\App\Http\Controllers\Backoffice\AccountingOverviewController::class, 'index'])->middleware('throttle:30,1');
        Route::get('/accounting/receivables', [\App\Http\Controllers\Backoffice\AccountingOverviewController::class, 'receivables']);
    });

    // Comptabilité propre de MUZAYA (recettes = abonnements, dépenses de la plateforme).
    Route::prefix('accounting/muzaya')->controller(\App\Http\Controllers\Backoffice\PlatformAccountingController::class)->group(function () {
        Route::middleware('backoffice:accounting.view')->group(function () {
            Route::get('/summary', 'summary');
            Route::get('/journal', 'journal');
            Route::get('/result.pdf', 'resultPdf');
            Route::get('/expenses', 'expenses');
            Route::get('/settings', 'settings');
        });
        Route::middleware('backoffice:accounting.manage')->group(function () {
            Route::post('/expenses', 'storeExpense');
            Route::post('/expenses/{expense}/cancel', 'cancelExpense')->whereNumber('expense');
        });
        Route::middleware('backoffice:accounting.settings')->group(function () {
            Route::patch('/settings', 'updateSettings');
            Route::post('/categories', 'storeCategory');
            Route::patch('/categories/{category}', 'updateCategory')->whereNumber('category');
            Route::post('/accounts', 'storeAccount');
            Route::patch('/accounts/{account}', 'updateAccount')->whereNumber('account');
        });
    });

    // Paramètres de la plateforme.
    // Textes du site PharmaConnect (titres, boutons, mentions).
    Route::middleware('backoffice:contents.manage')->group(function () {
        Route::get('/texts', [\App\Http\Controllers\Backoffice\SiteTextController::class, 'show']);
        Route::patch('/texts', [\App\Http\Controllers\Backoffice\SiteTextController::class, 'update']);
        // Descriptions des médicaments (toutes les fiches d'un même médicament).
        Route::get('/product-descriptions', [\App\Http\Controllers\Backoffice\ProductDescriptionController::class, 'index']);
        Route::patch('/product-descriptions', [\App\Http\Controllers\Backoffice\ProductDescriptionController::class, 'update']);
        Route::post('/product-descriptions/{product}/image', [\App\Http\Controllers\Backoffice\ProductDescriptionController::class, 'storeImage'])->whereNumber('product')->middleware('throttle:30,1');
        Route::delete('/product-descriptions/{product}/image', [\App\Http\Controllers\Backoffice\ProductDescriptionController::class, 'destroyImage'])->whereNumber('product');
    });

    Route::middleware('backoffice:settings.manage')->group(function () {
        Route::get('/settings', [\App\Http\Controllers\Backoffice\SettingsController::class, 'show']);
        Route::patch('/settings', [\App\Http\Controllers\Backoffice\SettingsController::class, 'update']);
    });

    // Abonnements des pharmacies (§13).
    Route::middleware('backoffice:subscriptions.view')->group(function () {
        Route::get('/subscriptions', [SubscriptionController::class, 'index']);
        Route::get('/subscriptions/{subscription}', [SubscriptionController::class, 'show'])->whereNumber('subscription');
        Route::get('/subscription-plans', [SubscriptionController::class, 'plans']);
    });
    Route::middleware('backoffice:subscriptions.manage')->group(function () {
        Route::post('/subscriptions', [SubscriptionController::class, 'store']);
        Route::post('/subscriptions/{subscription}/renew', [SubscriptionController::class, 'renew'])->whereNumber('subscription');
        Route::patch('/subscriptions/{subscription}/status', [SubscriptionController::class, 'status'])->whereNumber('subscription');
        Route::post('/subscription-plans', [SubscriptionController::class, 'storePlan']);
        Route::patch('/subscription-plans/{plan}', [SubscriptionController::class, 'updatePlan'])->whereNumber('plan');
    });

    Route::middleware('backoffice:admins.manage')->group(function () {
        Route::get('/administrators', [AdminController::class, 'index']);
        Route::post('/administrators', [AdminController::class, 'store']);
        Route::patch('/administrators/{admin}', [AdminController::class, 'update']);
        Route::delete('/administrators/{admin}', [AdminController::class, 'destroy']);
        Route::post('/administrators/{admin}/password', [AdminController::class, 'resetPassword']);
        Route::post('/administrators/{admin}/two-factor/reset', [AdminController::class, 'resetTwoFactor']);
        Route::get('/administrators/{admin}/logins', [AdminController::class, 'logins']);
        Route::post('/administrators/{admin}/assignments', [AdminController::class, 'storeAssignment']);
        Route::patch('/administrators/{admin}/assignments/{assignment}', [AdminController::class, 'updateAssignment'])->whereNumber('assignment');
        Route::delete('/administrators/{admin}/assignments/{assignment}', [AdminController::class, 'destroyAssignment'])->whereNumber('assignment');
    });

    Route::get('/roles', [RoleController::class, 'index'])->middleware('backoffice:admins.manage');
    // Personnes qui ont un rôle : attribuer / retirer (gestion des comptes).
    Route::middleware('backoffice:admins.manage')->group(function () {
        Route::get('/roles/{role}/members', [\App\Http\Controllers\Backoffice\RoleMemberController::class, 'index']);
        Route::post('/roles/{role}/members', [\App\Http\Controllers\Backoffice\RoleMemberController::class, 'store'])->middleware('throttle:30,1,bo-role-members');
        Route::delete('/roles/{role}/members/{member}', [\App\Http\Controllers\Backoffice\RoleMemberController::class, 'destroy'])->whereNumber('member');
    });
    Route::middleware('backoffice:roles.manage')->group(function () {
        Route::post('/roles', [RoleController::class, 'store']);
        Route::patch('/roles/{role}', [RoleController::class, 'update']);
        Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
    });

    /*
    | Espace d'une officine (back-office unique multi-pharmacies). Chaque route vérifie, côté Laravel,
    | le rattachement du compte à CETTE pharmacie et la permission d'officine demandée.
    */
    Route::prefix('officine/{shop}')->whereNumber('shop')->group(function () {
        Route::get('/', [Officine\WorkspaceController::class, 'show'])->middleware('officine:officine.orders.view');
        Route::get('/dashboard', [Officine\WorkspaceController::class, 'dashboard'])->middleware('officine:officine.dashboard');
        Route::get('/activity', [Officine\WorkspaceController::class, 'activity'])->middleware('officine:officine.staff.manage');

        Route::get('/products', [Officine\ProductController::class, 'index'])->middleware('officine:officine.products.view');
        Route::middleware('officine:officine.products.manage')->group(function () {
            Route::post('/products', [Officine\ProductController::class, 'store']);
            Route::patch('/products/{product}', [Officine\ProductController::class, 'update'])->whereNumber('product');
            Route::post('/products/{product}/publish', [Officine\ProductController::class, 'publish'])->whereNumber('product');
        });

        Route::middleware('officine:officine.stock.view')->group(function () {
            Route::get('/stock/movements', [Officine\StockController::class, 'movements']);
            Route::get('/stock/batches', [Officine\StockController::class, 'batches']);
        });
        Route::middleware('officine:officine.stock.manage')->group(function () {
            Route::post('/stock/movements', [Officine\StockController::class, 'store']);
            Route::post('/stock/batches/{batch}/withdraw', [Officine\StockController::class, 'withdraw'])->whereNumber('batch');
        });

        Route::middleware('officine:officine.orders.view')->group(function () {
            Route::get('/orders', [Officine\OrderController::class, 'index']);
            Route::get('/orders/{order}', [Officine\OrderController::class, 'show'])->whereNumber('order');
        });
        Route::patch('/orders/{order}/status', [Officine\OrderController::class, 'updateStatus'])->whereNumber('order')->middleware('officine:officine.orders.manage');

        // Livraisons de l'officine.
        Route::middleware('officine:officine.orders.view')->group(function () {
            Route::get('/deliveries', [Officine\DeliveryController::class, 'index']);
            Route::get('/deliveries/{order}', [Officine\DeliveryController::class, 'show'])->whereNumber('order');
            Route::get('/couriers', [Officine\DeliveryController::class, 'couriers']);
            Route::get('/couriers/{courier}', [Officine\DeliveryController::class, 'showCourier'])->whereNumber('courier');
        });
        Route::middleware('officine:officine.orders.manage')->group(function () {
            Route::post('/deliveries/{order}/assign', [Officine\DeliveryController::class, 'assign'])->whereNumber('order');
            Route::post('/deliveries/{order}/depart', [Officine\DeliveryController::class, 'depart'])->whereNumber('order');
            Route::post('/deliveries/{order}/deliver', [Officine\DeliveryController::class, 'deliver'])->whereNumber('order')->middleware('throttle:20,1,bo-deliver');
            Route::post('/deliveries/{order}/fail', [Officine\DeliveryController::class, 'fail'])->whereNumber('order');
            Route::post('/couriers', [Officine\DeliveryController::class, 'storeCourier']);
            Route::patch('/couriers/{courier}', [Officine\DeliveryController::class, 'updateCourier'])->whereNumber('courier');
            Route::delete('/couriers/{courier}', [Officine\DeliveryController::class, 'destroyCourier'])->whereNumber('courier');
            Route::post('/couriers/{courier}/settle', [Officine\DeliveryController::class, 'settleCourier'])->whereNumber('courier');
            Route::post('/couriers/{courier}/access', [Officine\DeliveryController::class, 'createAccess'])->whereNumber('courier')->middleware('throttle:20,1,bo-courier-access');
            Route::delete('/couriers/{courier}/access', [Officine\DeliveryController::class, 'revokeAccess'])->whereNumber('courier');
        });

        Route::middleware('officine:officine.staff.manage')->group(function () {
            Route::get('/team', [Officine\TeamController::class, 'index']);
            Route::post('/team', [Officine\TeamController::class, 'store']);
            Route::patch('/team/{member}', [Officine\TeamController::class, 'update'])->whereNumber('member');
            Route::post('/team/{member}/password', [Officine\TeamController::class, 'resetPassword'])->whereNumber('member');
        });

        Route::patch('/settings', [Officine\SettingsController::class, 'update'])->middleware('officine:officine.settings');
        Route::get('/subscription', [Officine\WorkspaceController::class, 'subscription'])->middleware('officine:officine.finance.view');

        // Fournisseurs et approvisionnements (§9).
        Route::controller(Officine\PurchasingController::class)->group(function () {
            Route::middleware('officine:officine.purchases.view')->group(function () {
                Route::get('/purchasing/summary', 'summary');
                Route::get('/suppliers', 'suppliers');
                Route::get('/purchase-orders', 'orders');
                Route::get('/purchase-orders/{order}', 'showOrder')->whereNumber('order');
                Route::get('/supplier-invoices', 'invoices');
            });
            Route::middleware('officine:officine.purchases.manage')->group(function () {
                Route::post('/suppliers', 'storeSupplier');
                Route::patch('/suppliers/{supplier}', 'updateSupplier')->whereNumber('supplier');
                Route::post('/purchase-orders', 'storeOrder');
                Route::patch('/purchase-orders/{order}', 'updateOrder')->whereNumber('order');
                Route::post('/purchase-orders/{order}/send', 'sendOrder')->whereNumber('order');
                Route::post('/purchase-orders/{order}/cancel', 'cancelOrder')->whereNumber('order');
                Route::post('/purchase-orders/{order}/close', 'closeOrder')->whereNumber('order');
                Route::post('/purchase-orders/{order}/receive', 'receive')->whereNumber('order')->middleware('throttle:60,1');
            });
            Route::middleware('officine:officine.invoices.manage')->group(function () {
                Route::get('/supplier-invoices/accounts', 'accounts');
                Route::post('/supplier-invoices', 'storeInvoice');
                Route::post('/supplier-invoices/{invoice}/payments', 'payInvoice')->whereNumber('invoice');
                Route::post('/supplier-invoices/{invoice}/cancel', 'cancelInvoice')->whereNumber('invoice');
            });
        });

        // Comptabilité de l'officine (§3.7, §12, §16).
        Route::prefix('accounting')->controller(Officine\AccountingController::class)->group(function () {
            Route::middleware('officine:officine.accounting.view')->group(function () {
                Route::get('/summary', 'summary');
                Route::get('/journal', 'journal');
                Route::get('/result.pdf', 'resultPdf');
                Route::get('/expenses', 'expenses');
                Route::get('/settings', 'settings');
            });
            Route::middleware('officine:officine.accounting.manage')->group(function () {
                Route::post('/expenses', 'storeExpense');
                Route::post('/expenses/{expense}/cancel', 'cancelExpense')->whereNumber('expense');
            });
            Route::middleware('officine:officine.accounting.settings')->group(function () {
                Route::patch('/settings', 'updateSettings');
                Route::post('/categories', 'storeCategory');
                Route::patch('/categories/{category}', 'updateCategory')->whereNumber('category');
                Route::post('/accounts', 'storeAccount');
                Route::patch('/accounts/{account}', 'updateAccount')->whereNumber('account');
            });
        });

        // Caisse et vente au comptoir (§10).
        Route::prefix('cash')->group(function () {
            Route::get('/', [Officine\CashController::class, 'state'])->middleware('officine:officine.sales.sell|officine.cash.manage|officine.finance.view');
            Route::get('/products', [Officine\CashController::class, 'products'])->middleware('officine:officine.sales.sell');
            Route::post('/sales', [Officine\CashController::class, 'sell'])->middleware(['officine:officine.sales.sell', 'throttle:120,1']);
            Route::post('/open', [Officine\CashController::class, 'open'])->middleware('officine:officine.cash.manage');
            Route::post('/close', [Officine\CashController::class, 'close'])->middleware('officine:officine.cash.manage');
            Route::post('/movements', [Officine\CashController::class, 'movement'])->middleware('officine:officine.cash.manage');
            Route::post('/sales/{sale}/cancel', [Officine\CashController::class, 'cancel'])->whereNumber('sale')->middleware('officine:officine.sales.cancel');
            Route::middleware('officine:officine.sales.sell|officine.finance.view')->group(function () {
                Route::get('/sales', [Officine\CashController::class, 'sales']);
                Route::get('/sales/{sale}', [Officine\CashController::class, 'showSale'])->whereNumber('sale');
                Route::get('/sales/{sale}/receipt', [Officine\CashController::class, 'receipt'])->whereNumber('sale');
                Route::get('/sessions', [Officine\CashController::class, 'sessions']);
                Route::get('/report', [Officine\CashController::class, 'report']);
            });
        });

        Route::middleware('officine:officine.support')->group(function () {
            Route::get('/support', [Officine\SupportController::class, 'index']);
            Route::post('/support', [Officine\SupportController::class, 'store'])->middleware('throttle:10,1');
            Route::get('/support/{ticket}', [Officine\SupportController::class, 'show'])->whereNumber('ticket');
            Route::post('/support/{ticket}/reply', [Officine\SupportController::class, 'reply'])->whereNumber('ticket')->middleware('throttle:30,1');
        });
    });
});
