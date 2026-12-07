<?php

use App\Http\Controllers\Backoffice\AdminController;
use App\Http\Controllers\Backoffice\AuditController;
use App\Http\Controllers\Backoffice\AuthController;
use App\Http\Controllers\Backoffice\DashboardController;
use App\Http\Controllers\Backoffice\OrderController;
use App\Http\Controllers\Backoffice\PharmacyController;
use App\Http\Controllers\Backoffice\ProductController;
use App\Http\Controllers\Backoffice\RoleController;
use App\Http\Controllers\Backoffice\UserController;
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

    Route::middleware('backoffice:pharmacies.view')->group(function () {
        Route::get('/pharmacies', [PharmacyController::class, 'index']);
        Route::get('/pharmacies/{shop}', [PharmacyController::class, 'show']);
    });
    Route::post('/pharmacies/{shop}/verify', [PharmacyController::class, 'verify'])->middleware('backoffice:pharmacies.validate');
    Route::post('/pharmacies/{shop}/suspend', [PharmacyController::class, 'suspend'])->middleware('backoffice:pharmacies.suspend');
    Route::post('/pharmacies/{shop}/reactivate', [PharmacyController::class, 'reactivate'])->middleware('backoffice:pharmacies.suspend');
    Route::patch('/pharmacies/{shop}', [PharmacyController::class, 'update'])->middleware('backoffice:pharmacies.edit');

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
});
