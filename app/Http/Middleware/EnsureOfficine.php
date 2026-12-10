<?php

namespace App\Http\Middleware;

use App\Models\Backoffice\StaffUser;
use App\Models\Shop;
use App\Support\AppContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Espace d'une officine dans le back-office (routes /officine/{shop}/…) : isolation des données (§17, §19).
 *
 * Accès seulement si le compte est rattaché à CETTE pharmacie avec la permission demandée,
 * ou membre de l'équipe MUZAYA autorisé (super administrateur : tout ; « pharmacies.view » : consultation).
 * La pharmacie vérifiée est mémorisée pour les contrôleurs et le journal (officine_shop_id).
 */
class EnsureOfficine
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        abort_unless(AppContext::isBackoffice(), 404);

        $user = $request->user();
        if (!$user instanceof StaffUser) {
            return response()->json(['message' => 'Veuillez vous connecter au back-office.'], 401);
        }
        if (!$user->active) {
            $user->currentAccessToken()?->delete();

            return response()->json(['message' => 'Ce compte est désactivé.'], 403);
        }

        $shopId = (int) $request->route('shop');
        // Pharmacie inexistante ou accès refusé : même réponse, pour ne rien révéler.
        // « a|b » : l'une des permissions suffit.
        $allowed = collect(explode('|', $permission))->contains(fn ($p) => $user->canInPharmacy($shopId, $p));
        if ($shopId <= 0 || !$allowed || !Shop::whereKey($shopId)->exists()) {
            return response()->json(['message' => 'Vous n’avez pas accès à cette pharmacie ou à ce module.'], 403);
        }

        $request->attributes->set('officine_shop_id', $shopId);
        $request->attributes->set('officine_role', $user->membership($shopId)?->role?->slug ?? $user->role?->slug);

        return $next($request);
    }
}
