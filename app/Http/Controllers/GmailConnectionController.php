<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GmailTokenStore;
use App\Services\OrderMailer;
use App\Support\AppContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

/**
 * Connexion (une seule fois) du compte Gmail qui envoie
 * les e-mails de commande, via OAuth Google.
 */
class GmailConnectionController extends Controller
{
    private const SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    public function __construct(
        private GmailTokenStore $store,
        private OrderMailer $mailer
    ) {
    }

    /**
     * État du compte expéditeur.
     *
     * On vérifie que Google accepte toujours l'autorisation :
     * si elle a été révoquée ou a expiré, l'admin doit reconnecter Gmail.
     */
    public function status(): JsonResponse
    {
        $email = $this->store->email();
        $valid = false;

        if ($email) {
            try {
                $this->store->accessToken();
                $valid = true;
            } catch (\RuntimeException $e) {
                Log::warning('Gmail expéditeur : autorisation invalide', [
                    'raison' => $e->getMessage(),
                ]);
            }
        }

        // Connexion valide : on renvoie les mails restés en attente.
        if ($valid && $this->mailer->pendingCount() > 0) {
            $this->retryPendingSafely();
        }

        return response()->json([
            'connected' => $valid,
            'email' => $email,
            'needs_reconnect' => $email !== null && !$valid,
            'pending_emails' => $this->mailer->pendingCount(),
        ]);
    }

    /**
     * URL Google à ouvrir par le navigateur de l'admin.
     * Le "state" chiffré identifie l'admin, car le retour
     * de Google n'a pas de token Bearer.
     */
    public function connectUrl(Request $request): JsonResponse
    {
        $state = Crypt::encryptString(json_encode([
            'purpose' => 'gmail-sender',
            'uid' => $request->user()->id,
            // Lie l'autorisation au site : un state ShopX rejoué avec le préfixe
            // PharmaConnect (ou l'inverse) est refusé au retour.
            'app' => AppContext::current(),
            'exp' => now()->addMinutes(10)->timestamp,
        ]));

        $url = $this->driver()
            ->setScopes(['openid', 'profile', 'email', self::SCOPE])
            ->with([
                'access_type' => 'offline',
                'prompt' => 'consent',
                // Préfixé pour PharmaConnect : le retour revient dans sa base.
                'state' => AppContext::state($state),
            ])
            ->redirect()
            ->getTargetUrl();

        return response()->json(['url' => $url]);
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            $state = json_decode(Crypt::decryptString(AppContext::stripState($request->query('state'))), true);

            $admin = User::find($state['uid'] ?? null);

            if (
                ($state['purpose'] ?? null) !== 'gmail-sender' ||
                ($state['app'] ?? AppContext::SHOPX) !== AppContext::current() ||
                !$admin ||
                $admin->role !== 'admin' ||
                ($state['exp'] ?? 0) < now()->timestamp ||
                $request->query('error')
            ) {
                Log::warning('Gmail callback refusé', [
                    'admin_trouve' => (bool) $admin,
                    'role' => $admin?->role,
                    'expire' => ($state['exp'] ?? 0) < now()->timestamp,
                    'erreur_google' => $request->query('error'),
                ]);

                return $this->back('error');
            }

            $googleUser = $this->driver()->user();

            if (
                !$googleUser->refreshToken ||
                !in_array(self::SCOPE, $googleUser->approvedScopes ?? [], true)
            ) {
                Log::warning('Gmail callback : permission manquante', [
                    'refresh_token' => (bool) $googleUser->refreshToken,
                    'scopes' => $googleUser->approvedScopes ?? null,
                ]);

                return $this->back('missing-permission');
            }

            $this->store->save($googleUser->getEmail(), $googleUser->refreshToken);

            // Gmail de nouveau disponible : envoyer les mails en attente.
            $this->retryPendingSafely();

            return $this->back('connected');
        } catch (\Throwable $e) {
            report($e);

            return $this->back('error');
        }
    }

    private function retryPendingSafely(): void
    {
        try {
            $this->mailer->retryPending();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function driver()
    {
        return Socialite::driver('google')
            ->stateless()
            ->redirectUrl(config('services.google.gmail_redirect'));
    }

    private function back(string $status): RedirectResponse
    {
        return redirect()->away(
            rtrim((string) config('services.frontend.url'), '/')
            . '/' . ltrim((string) config('services.google.gmail_return_path', '/Admin'), '/')
            . '?gmail=' . $status
        );
    }
}
