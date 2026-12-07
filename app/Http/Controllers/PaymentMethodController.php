<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    /**
     * Modes de paiement proposés au client (Panier).
     */
    public function available(Request $request): JsonResponse
    {
        // ?all=1 (PharmaConnect) : aussi les modes « À venir », pour les afficher grisés.
        // Sans paramètre (ShopX) : uniquement les modes activés, comme avant.
        if ($request->boolean('all')) {
            return response()->json(
                PaymentMethod::where(fn ($q) => $q->where('enabled', true)->orWhere('coming_soon', true))
                    ->orderBy('position')
                    ->get(['code', 'name', 'description', 'enabled', 'coming_soon'])
            );
        }

        return response()->json(
            PaymentMethod::enabled()->get(['code', 'name', 'description'])
        );
    }

    /**
     * Admin : tous les modes, activés ou non.
     */
    public function index(): JsonResponse
    {
        return response()->json(
            PaymentMethod::orderBy('position')->get()
        );
    }

    /**
     * Admin : activer / désactiver un mode, modifier son libellé.
     */
    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        // Un mode « À venir » n'est pas encore intégré : l'activer laisserait des clients
        // choisir un paiement qui n'existe pas.
        if (($validated['enabled'] ?? false) && $paymentMethod->coming_soon) {
            return response()->json([
                'message' => 'Ce mode de paiement n’est pas encore disponible (intégration à venir).',
            ], 422);
        }

        // Garder au moins un mode actif, sinon plus personne ne peut commander.
        if (
            array_key_exists('enabled', $validated) &&
            !$validated['enabled'] &&
            $paymentMethod->enabled &&
            PaymentMethod::where('enabled', true)->count() <= 1
        ) {
            return response()->json([
                'message' => 'Au moins un mode de paiement doit rester activé.',
            ], 422);
        }

        $paymentMethod->update($validated);

        return response()->json([
            'message' => 'Mode de paiement mis à jour.',
            'payment_method' => $paymentMethod,
        ]);
    }
}
