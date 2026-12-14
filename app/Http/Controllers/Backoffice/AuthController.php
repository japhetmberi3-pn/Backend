<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffLoginLog;
use App\Models\Backoffice\StaffUser;
use App\Services\StaffTwoFactor;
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

        // Double authentification : le mot de passe seul ne donne pas encore accès.
        if (StaffTwoFactor::enabled($user)) {
            $this->log($email, $user->id, false, 'mot de passe correct, code de vérification demandé', $request);

            return response()->json([
                'two_factor' => true,
                'challenge' => StaffTwoFactor::createChallenge($user),
                'message' => 'Saisissez le code de votre application d’authentification.',
            ]);
        }

        return $this->issueToken($user, $request);
    }

    /** Deuxième étape : code à 6 chiffres de l'application, ou code de secours. */
    public function twoFactor(Request $request): JsonResponse
    {
        abort_unless(\App\Support\AppContext::isBackoffice(), 404);
        $data = $request->validate([
            'challenge' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'max:20'],
        ]);

        $user = StaffTwoFactor::challengeUser($data['challenge']);
        if (!$user) {
            return response()->json(['message' => 'La vérification a expiré ou a échoué trop de fois. Reconnectez-vous.', 'expired' => true], 422);
        }
        if (!$user->active) {
            StaffTwoFactor::forgetChallenge($data['challenge']);

            return response()->json(['message' => 'Ce compte administrateur est désactivé.'], 403);
        }
        if (!StaffTwoFactor::check($user, $data['code'])) {
            $this->log($user->email, $user->id, false, 'code de vérification incorrect', $request);

            return response()->json(['message' => 'Code incorrect.', 'errors' => ['code' => ['Code incorrect ou déjà utilisé.']]], 422);
        }

        StaffTwoFactor::forgetChallenge($data['challenge']);

        return $this->issueToken($user, $request);
    }

    private function issueToken(StaffUser $user, Request $request): JsonResponse
    {
        $this->log($user->email, $user->id, true, null, $request);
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

    public const RESET_MINUTES = 60;

    /** « Mot de passe oublié » : même réponse que le compte existe ou non. */
    public function forgot(Request $request): JsonResponse
    {
        abort_unless(\App\Support\AppContext::isBackoffice(), 404);
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = Str::lower($data['email']);
        $answer = ['message' => 'Si un compte du back-office correspond à cette adresse, un e-mail vient de lui être envoyé avec un lien valable ' . self::RESET_MINUTES . ' minutes.'];

        $user = StaffUser::where('email', $email)->where('active', true)->first();
        $db = \Illuminate\Support\Facades\DB::connection('backoffice')->table('staff_password_resets');
        $recent = $db->where('email', $email)->where('created_at', '>', now()->subMinute())->exists();
        if (!$user || $recent) {
            return response()->json($answer);
        }

        $token = Str::random(64);
        \Illuminate\Support\Facades\DB::connection('backoffice')->table('staff_password_resets')->updateOrInsert(['email' => $email], ['token' => Hash::make($token), 'created_at' => now()]);
        $url = rtrim((string) config('backoffice.frontend_url'), '/') . '/admin/mot-de-passe/nouveau?' . http_build_query(['token' => $token, 'email' => $email]);

        try {
            \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Mail\StaffPasswordResetMail($user, $url, self::RESET_MINUTES));
        } catch (\Throwable $e) {
            report($e);
            \Illuminate\Support\Facades\DB::connection('backoffice')->table('staff_password_resets')->where('email', $email)->delete();

            return response()->json(['message' => 'L’e-mail n’a pas pu être envoyé. Réessayez dans quelques minutes ou contactez votre administrateur.'], 503);
        }
        StaffAuditLog::record('admin.password_reset_requested', $user, label: $user->name);

        return response()->json($answer);
    }

    public function reset(Request $request): JsonResponse
    {
        abort_unless(\App\Support\AppContext::isBackoffice(), 404);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
        ]);
        $email = Str::lower($data['email']);
        $table = fn () => \Illuminate\Support\Facades\DB::connection('backoffice')->table('staff_password_resets');
        $row = $table()->where('email', $email)->first();
        $invalid = ['message' => 'Ce lien n’est plus valable. Refaites une demande de mot de passe oublié.', 'errors' => ['token' => ['Lien expiré ou déjà utilisé.']]];

        if (!$row || !Hash::check($data['token'], $row->token) || now()->subMinutes(self::RESET_MINUTES)->gt($row->created_at)) {
            return response()->json($invalid, 422);
        }
        $user = StaffUser::where('email', $email)->where('active', true)->first();
        if (!$user) {
            $table()->where('email', $email)->delete();

            return response()->json($invalid, 422);
        }

        $user->forceFill(['password' => $data['password'], 'password_changed_at' => now()])->save();
        $user->tokens()->delete();
        $table()->where('email', $email)->delete();
        StaffAuditLog::record('admin.password_reset_by_email', $user, label: $user->name);

        return response()->json(['message' => 'Votre mot de passe a été modifié. Vous pouvez vous connecter.']);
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
