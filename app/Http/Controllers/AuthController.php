<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Inscription
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['sometimes', 'in:client,vendeur'],
        ]);

        // Inscriptions ouvertes ou fermées (Paramètres du back-office).
        $role = $validated['role'] ?? 'client';
        abort_if(\App\Services\Settings::bool('maintenance_mode'), 503, 'La plateforme est en maintenance : les inscriptions reprendront très bientôt.');
        abort_if($role === 'client' && !\App\Services\Settings::bool('client_registration_open'), 403, 'Les inscriptions de clients sont momentanément fermées.');
        // PharmaConnect : les pharmacies sont inscrites par l'équipe PharmaConnect depuis le back-office, jamais en ligne.
        abort_if($role === 'vendeur' && \App\Support\AppContext::isPharma(), 403, 'Les pharmacies sont inscrites par l’équipe PharmaConnect. Contactez-nous pour référencer votre officine.');

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'] ?? 'client',
        ]);

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'message' => 'Utilisateur créé avec succès.',
            'user' => $user,
            'token' => $token,
        ], 201);
    }

    /**
     * Connexion
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where(
            'email',
            $validated['email']
        )->first();

        if (
            !$user ||
            !Hash::check(
                $validated['password'],
                $user->password
            )
        ) {
            throw ValidationException::withMessages([
                'email' => ['Les identifiants sont incorrects.'],
            ]);
        }

        // Compte suspendu depuis le back-office.
        if ($user->suspended_at) {
            return response()->json([
                'message' => 'Votre compte est suspendu. Contactez le support PharmaConnect.',
            ], 403);
        }

        $token = $user
            ->createToken('api-token')
            ->plainTextToken;

        return response()->json([
            'message' => 'Connexion réussie.',
            'user' => $user,
            'token' => $token,
        ]);
    }

    /**
     * Déconnexion
     */
    public function logout(Request $request)
    {
        $request
            ->user()
            ->currentAccessToken()
            ->delete();

        return response()->json([
            'message' => 'Déconnexion réussie.',
        ]);
    }
}