<?php

use App\Http\Controllers\Backoffice\AdminController;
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

Route::middleware(['auth:sanctum', 'backoffice'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/me/password', [AuthController::class, 'password'])->middleware('throttle:10,1');

    Route::get('/dashboard', DashboardController::class)->middleware('backoffice:dashboard.view');

    // Recherche d'adresse (OpenStreetMap) pour placer une pharmacie sur la carte.
    Route::get('/geocode', \App\Http\Controllers\GeocodeController::class)->middleware('throttle:20,1');

    Route::middleware('backoffice:pharmacies.view')->group(function () {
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
        Route::post('/administrators/{admin}/password', [AdminController::class, 'resetPassword']);
        Route::get('/administrators/{admin}/logins', [AdminController::class, 'logins']);
    });

    Route::get('/roles', [RoleController::class, 'index'])->middleware('backoffice:admins.manage');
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

        Route::middleware('officine:officine.staff.manage')->group(function () {
            Route::get('/team', [Officine\TeamController::class, 'index']);
            Route::post('/team', [Officine\TeamController::class, 'store']);
            Route::patch('/team/{member}', [Officine\TeamController::class, 'update'])->whereNumber('member');
            Route::post('/team/{member}/password', [Officine\TeamController::class, 'resetPassword'])->whereNumber('member');
        });

        Route::patch('/settings', [Officine\SettingsController::class, 'update'])->middleware('officine:officine.settings');
        Route::get('/subscription', [Officine\WorkspaceController::class, 'subscription'])->middleware('officine:officine.finance.view');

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
