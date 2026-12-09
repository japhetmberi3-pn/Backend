<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\AppContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    /**
     * Redirige l'utilisateur vers la page de connexion Google.
     */
    public function redirect(): RedirectResponse
    {
        // Socialite réutilise le même objet d'une requête à l'autre dans un processus
        // longue durée : on fixe TOUJOURS scopes et paramètres, pour qu'un "state"
        // PharmaConnect ou le scope Gmail d'une requête précédente ne fuie pas ici.
        return Socialite::driver('google')
            ->stateless()
            ->redirectUrl(config('services.google.redirect'))
            ->setScopes(['openid', 'profile', 'email'])
            // PharmaConnect : le "state" ramène le retour de Google vers sa base.
            ->with(AppContext::isPharma() ? ['state' => AppContext::state('login')] : [])
            ->redirect();
    }

    /**
     * Gère le retour de Google après l'authentification.
     */
    public function callback(Request $request): RedirectResponse
    {
        // Retour de la connexion du Gmail expéditeur (même URI de redirection,
        // reconnue à son paramètre "state" ; la connexion au site n'envoie rien, ou "login").
        $state = AppContext::stripState($request->query('state'));

        if ($state !== '' && $state !== 'login') {
            $request->query->set('state', $state);

            return app(GmailConnectionController::class)->callback($request);
        }

        // Google renvoie ?error=... (accès refusé, scope invalide, etc.)
        if ($request->filled('error')) {
            Log::warning('Connexion Google : erreur renvoyée par Google', [
                'error' => $request->query('error'),
            ]);

            return $this->redirectToFrontendWithError();
        }

        try {
            // 1. Récupérer les informations de l'utilisateur Google
            $googleUser = Socialite::driver('google')
                ->stateless()
                ->user();

            // 2. Refuser les emails non vérifiés par Google :
            //    sinon on pourrait se connecter au compte d'autrui.
            $email = $googleUser->getEmail();
            $googleId = (string) $googleUser->getId();

            if (
                !$email ||
                !$googleId ||
                !filter_var(
                    $googleUser->user['email_verified'] ?? false,
                    FILTER_VALIDATE_BOOLEAN
                )
            ) {
                Log::warning('Connexion Google : email absent ou non vérifié par Google');

                return $this->redirectToFrontendWithError();
            }

            // 3. Retrouver le compte (par google_id, sinon par email).
            $user = User::where('google_id', $googleId)->first()
                ?? User::where('email', $email)->first();

            if (!$user && (!\App\Services\Settings::bool('client_registration_open') || \App\Services\Settings::bool('maintenance_mode'))) {
                // Inscriptions fermées : pas de nouveau compte par Google non plus.
                return $this->redirectToFrontendWithError();
            }

            if (!$user) {
                $user = User::create([
                    'name' => $googleUser->getName() ?: $email,
                    'email' => $email,
                    'google_id' => $googleId,
                    'password' => str()->random(64),
                ]);
            } elseif (!$user->google_id) {
                // Première liaison d'un compte existant à Google.
                // Si l'email n'avait jamais été vérifié, le compte a pu
                // être créé par quelqu'un d'autre avec cet email :
                // on invalide son mot de passe et ses sessions.
                if (!$user->email_verified_at) {
                    $user->tokens()->delete();
                    $user->password = str()->random(64);
                }

                $user->google_id = $googleId;
            } elseif ($user->suspended_at) {
                return $this->redirectToFrontendWithError();
            } elseif ($user->google_id !== $googleId) {
                // L'email appartient déjà à un autre compte Google.
                Log::warning('Connexion Google : email déjà lié à un autre compte Google', [
                    'user_id' => $user->id,
                ]);

                return $this->redirectToFrontendWithError();
            }

            // Google a vérifié l'email.
            if (!$user->email_verified_at) {
                $user->email_verified_at = now();
            }

            $wasCreated = $user->wasRecentlyCreated;
            $user->save();

            ActivityLog::record(
                $wasCreated ? 'auth.register' : 'auth.google',
                $wasCreated ? 'Inscription avec Google' : 'Connexion avec Google',
                ['user_id' => $user->id, 'status' => 302, 'meta' => ['email' => $email]],
            );

            // 4. Générer le token Sanctum
            $token = $user
                ->createToken('auth_token')
                ->plainTextToken;

            // 5. Rediriger l'utilisateur vers Next.js
            return $this->redirectToFrontend($token);

        } catch (\Throwable $exception) {
            // En cas d'erreur : garder la trace, puis retourner vers Next.js
            report($exception);

            return $this->redirectToFrontendWithError();
        }
    }

    /**
     * Redirige l'utilisateur vers la page callback de Next.js
     * avec le token d'authentification.
     */
    private function redirectToFrontend(string $token): RedirectResponse
    {
        $frontendUrl = config('services.frontend.url');

        return redirect()->away(
            $frontendUrl
            . '/auth/google/callback#token='
            . urlencode($token)
        );
    }

    /**
     * Redirige vers Next.js lorsqu'une erreur survient.
     */
    private function redirectToFrontendWithError(): RedirectResponse
    {
        ActivityLog::record('auth.google', 'Échec de connexion avec Google', [
            'level' => ActivityLog::WARNING,
            'status' => 302,
        ]);

        $frontendUrl = config('services.frontend.url');

        return redirect()->away(
            $frontendUrl
            . '/auth/google/callback?error='
            . urlencode(
                'La connexion avec Google a échoué.'
            )
        );
    }
}