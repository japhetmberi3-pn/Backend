<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * Mettre à jour la photo de profil de l'utilisateur connecté.
     */
    public function updatePhoto(Request $request): JsonResponse
    {
        // Validation de la photo
        $request->validate([
            'profile_photo' => [
                'required',
                'image',
                'mimes:jpeg,jpg,png,webp',
                'max:2048',
            ],
        ]);

        // Récupérer l'utilisateur connecté
        $user = $request->user();

        // Supprimer l'ancienne photo si elle existe
        if ($user->profile_photo) {
            Storage::disk('public')->delete(
                $user->profile_photo
            );
        }

        // Enregistrer la nouvelle photo
        $path = $request->file('profile_photo')
            ->store(\App\Support\AppContext::storageDir('profile-photos'), 'public');

        // Enregistrer le chemin dans la base de données
        $user->update([
            'profile_photo' => $path,
        ]);

        // Retourner l'utilisateur mis à jour
        return response()->json([
            'message' => 'Photo de profil mise à jour avec succès.',
            'profile_photo' => $path,
            'profile_photo_url' => asset('storage/' . $path),
            'user' => $user->fresh(),
        ]);
    }

    /**
     * Supprimer la photo de profil de l'utilisateur connecté.
     */
    public function deletePhoto(Request $request): JsonResponse
    {
        // Récupérer l'utilisateur connecté
        $user = $request->user();

        // Supprimer le fichier physique s'il existe
        if ($user->profile_photo) {
            Storage::disk('public')->delete(
                $user->profile_photo
            );
        }

        // Retirer la photo de la base de données
        $user->update([
            'profile_photo' => null,
        ]);

        // Retourner l'utilisateur mis à jour
        return response()->json([
            'message' => 'Photo de profil supprimée avec succès.',
            'profile_photo' => null,
            'profile_photo_url' => null,
            'user' => $user->fresh(),
        ]);
    }

    /**
     * Changer son mot de passe (ex. : le mot de passe provisoire remis à un pharmacien).
     * Les autres sessions ouvertes sont fermées ; la session en cours reste active.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'max:255', Password::min(8)->letters()->numbers()],
        ], [
            'password.confirmed' => 'La confirmation ne correspond pas au nouveau mot de passe.',
        ]);

        $user = $request->user();
        if (!Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Mot de passe actuel incorrect.']);
        }
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Choisissez un mot de passe différent de l’actuel.']);
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $current = $user->currentAccessToken();
        $user->tokens()->when($current?->id, fn ($q, $id) => $q->where('id', '!=', $id))->delete();

        return response()->json(['message' => 'Mot de passe modifié. Vos autres sessions ont été fermées.']);
    }
}
