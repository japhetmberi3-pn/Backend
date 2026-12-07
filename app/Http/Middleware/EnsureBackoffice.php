<?php

namespace App\Http\Middleware;

use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes du back-office : uniquement en contexte back-office (X-App: pharmaconnect-admin),
 * pour un membre de l'équipe actif. Un jeton PharmaConnect ou ShopX n'y donne jamais accès.
 */
class EnsureBackoffice
{
    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        abort_unless(AppContext::isBackoffice(), 404);

        $user = $request->user();

        if (!$user instanceof StaffUser) {
            return response()->json(['message' => 'Veuillez vous connecter au back-office.'], 401);
        }

        if (!$user->active) {
            $user->currentAccessToken()?->delete();

            return response()->json(['message' => 'Ce compte administrateur est désactivé.'], 403);
        }

        if ($permission && !$user->hasPermission($permission)) {
            return response()->json(['message' => 'Vous n’avez pas la permission d’accéder à ce module.'], 403);
        }

        return $next($request);
    }
}
