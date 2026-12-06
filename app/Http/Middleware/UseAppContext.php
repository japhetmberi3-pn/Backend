<?php

namespace App\Http\Middleware;

use App\Support\AppContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Premier middleware : choisit la base et la config du site (ShopX ou PharmaConnect)
 * avant toute authentification ou requête SQL.
 */
class UseAppContext
{
    public function handle(Request $request, Closure $next): Response
    {
        AppContext::use(AppContext::detect($request));

        return $next($request);
    }
}
