<?php

namespace App\Http\Middleware;

use App\Support\AppContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PharmaConnect est réservé aux comptes connectés : catalogue, pharmacies et itinéraire
 * ne sont servis qu'avec un jeton valide. ShopX reste public (même routes, autre contexte).
 */
class PharmaMembersOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (AppContext::isPharma() && !$request->user('sanctum')) {
            return response()->json(['message' => 'Connectez-vous pour accéder à PharmaConnect.'], 401);
        }

        return $next($request);
    }
}
