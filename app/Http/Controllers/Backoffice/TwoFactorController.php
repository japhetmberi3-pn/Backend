<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Services\StaffTwoFactor;
use App\Support\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Réglage de la double authentification par le membre lui-même (Mon compte → Sécurité). */
class TwoFactorController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'enabled' => StaffTwoFactor::enabled($user),
            'required' => StaffTwoFactor::required($user),
            'confirmed_at' => $user->two_factor_confirmed_at,
            'recovery_codes_left' => StaffTwoFactor::enabled($user) ? StaffTwoFactor::recoveryCodesLeft($user) : 0,
        ]);
    }

    /** Étape 1 : nouvelle clé + QR code (mot de passe exigé). */
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->checkPassword($request);
        if (StaffTwoFactor::enabled($user)) {
            return response()->json(['message' => 'La double authentification est déjà activée. Désactivez-la d’abord pour changer de téléphone.'], 422);
        }
        $secret = StaffTwoFactor::begin($user);

        return response()->json([
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'uri' => Totp::uri('PharmaConnect', $user->email, $secret),
        ]);
    }

    /** Étape 2 : premier code de l'application → activée ; codes de secours affichés une fois. */
    public function confirm(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        if (StaffTwoFactor::enabled($user)) {
            return response()->json(['message' => 'La double authentification est déjà activée.'], 422);
        }
        if (!StaffTwoFactor::secret($user)) {
            return response()->json(['message' => 'Commencez par scanner le QR code.'], 422);
        }
        if (!preg_match('/^\d{3}\s?\d{3}$/', trim($data['code'])) || !StaffTwoFactor::check($user, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Code incorrect. Vérifiez l’heure de votre téléphone et saisissez le code affiché maintenant.']);
        }

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $codes = StaffTwoFactor::newRecoveryCodes($user);
        // Les autres sessions ouvertes avec le seul mot de passe sont fermées.
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();
        StaffAuditLog::record('admin.two_factor_enabled', $user, label: $user->name);

        return response()->json(['message' => 'Double authentification activée.', 'recovery_codes' => $codes, 'user' => $user->fresh()->toProfile()]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->checkPassword($request);
        abort_unless(StaffTwoFactor::enabled($user), 422, 'La double authentification n’est pas activée.');
        $codes = StaffTwoFactor::newRecoveryCodes($user);
        StaffAuditLog::record('admin.two_factor_codes_renewed', $user, label: $user->name);

        return response()->json(['message' => 'Nouveaux codes de secours créés. Les anciens ne fonctionnent plus.', 'recovery_codes' => $codes]);
    }

    /** Désactivation : mot de passe ET code exigés ; impossible si elle est obligatoire. */
    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->checkPassword($request);
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        if (StaffTwoFactor::required($user)) {
            return response()->json(['message' => 'La double authentification est obligatoire pour votre compte : elle ne peut pas être désactivée.'], 422);
        }
        if (!StaffTwoFactor::enabled($user)) {
            return response()->json(['message' => 'La double authentification n’est pas activée.'], 422);
        }
        if (!StaffTwoFactor::check($user, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Code incorrect ou déjà utilisé.']);
        }

        StaffTwoFactor::disable($user);
        StaffAuditLog::record('admin.two_factor_disabled', $user, label: $user->name);

        return response()->json(['message' => 'Double authentification désactivée.', 'user' => $user->fresh()->toProfile()]);
    }

    private function checkPassword(Request $request): void
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:255']]);
        if (!Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'Mot de passe incorrect.']);
        }
    }
}
