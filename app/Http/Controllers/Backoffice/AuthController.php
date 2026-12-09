<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffLoginLog;
use App\Models\Backoffice\StaffUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Connexion au back-office (§18) : jeton à durée limitée, tentatives limitées,
 * historique de chaque tentative.
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        abort_unless(\App\Support\AppContext::isBackoffice(), 404);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $email = Str::lower($data['email']);
        $key = 'backoffice-login:' . $email . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, \App\Services\Settings::get('backoffice_max_login_attempts'))) {
            $this->log($email, null, false, 'bloqué (trop de tentatives)', $request);
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            return response()->json(['message' => "Trop de tentatives. Réessayez dans {$minutes} min."], 429);
        }

        $user = StaffUser::where('email', $email)->first();

        if (!$user || !Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, (int) \App\Services\Settings::get('backoffice_lockout_minutes') * 60);
            $this->log($email, $user?->id, false, 'identifiants incorrects', $request);

            return response()->json(['message' => 'Identifiants incorrects.'], 422);
        }

        if (!$user->active) {
            $this->log($email, $user->id, false, 'compte désactivé', $request);

            return response()->json(['message' => 'Ce compte administrateur est désactivé.'], 403);
        }

        RateLimiter::clear($key);
        $this->log($email, $user->id, true, null, $request);
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();

        $minutes = (int) \App\Services\Settings::get('backoffice_session_minutes');
        $token = $user->createToken('backoffice', ['*'], now()->addMinutes($minutes));

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at,
            'user' => $user->toProfile(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()->toProfile()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Déconnecté.']);
    }

    /** Changement de son propre mot de passe : ferme les autres sessions. */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
        ]);

        $user = $request->user();

        if (!Hash::check($data['current_password'], $user->password)) {
            return response()->json(['message' => 'Mot de passe actuel incorrect.', 'errors' => ['current_password' => ['Mot de passe actuel incorrect.']]], 422);
        }

        $user->forceFill(['password' => $data['password'], 'password_changed_at' => now()])->save();
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();
        StaffAuditLog::record('admin.password_changed', $user, label: $user->name);

        return response()->json(['message' => 'Mot de passe modifié. Vos autres sessions ont été fermées.']);
    }

    private function log(string $email, ?int $userId, bool $success, ?string $reason, Request $request): void
    {
        StaffLoginLog::create([
            'staff_user_id' => $userId,
            'email' => Str::limit($email, 250),
            'success' => $success,
            'reason' => $reason,
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250),
        ]);
    }
}
