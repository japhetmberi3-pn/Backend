<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\LogActivity;
use App\Http\Middleware\UseAppContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\UpdateLastSeen;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        // Back-office PharmaConnect (MUZAYA) : /api/backoffice/*
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('api')
                ->prefix('api/backoffice')
                ->group(base_path('routes/backoffice.php'));
        },
    )
    ->withBroadcasting(
        __DIR__ . '/../routes/channels.php',
        [
            'prefix' => 'api',
            'middleware' => ['api', 'auth:sanctum'],
        ],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'last.seen' => UpdateLastSeen::class,
            'backoffice' => \App\Http\Middleware\EnsureBackoffice::class,
            'officine' => \App\Http\Middleware\EnsureOfficine::class,
            'pharma.members' => \App\Http\Middleware\PharmaMembersOnly::class,
        ]);

        // ShopX ou PharmaConnect : choisit la base (laravel / pharmaconnect) avant tout le reste.
        $middleware->prepend(UseAppContext::class);

        // Journal d'activité (table activity_logs, onglet « Journal » de l'admin).
        $middleware->api(append: [LogActivity::class]);

        // En-têtes de sécurité (version de PHP masquée, nosniff, pas d'iframe).
        $middleware->append(\App\Http\Middleware\ApiSecurityHeaders::class);

        $middleware->redirectGuestsTo(function (Request $request) {
            return null;
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) =>
                $request->is('api/*') || $request->expectsJson()
        );
    })
    ->create();