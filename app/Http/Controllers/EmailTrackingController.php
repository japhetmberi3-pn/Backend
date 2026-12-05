<?php

namespace App\Http\Controllers;

use App\Models\EmailLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Suivi des e-mails de commande :
 * - pixel d'ouverture (public, appelé par la messagerie du destinataire) ;
 * - liste et statistiques pour le dashboard admin.
 */
class EmailTrackingController extends Controller
{
    /**
     * GIF transparent 1×1.
     */
    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    /**
     * Pixel de suivi : enregistre l'ouverture de l'e-mail.
     *
     * Renvoie toujours l'image, même si le jeton est inconnu,
     * pour ne rien révéler à celui qui teste des jetons.
     */
    public function open(string $token): Response
    {
        $log = EmailLog::where('tracking_token', $token)->first();

        if ($log) {
            $now = now();

            $log->forceFill([
                'opened_at' => $log->opened_at ?? $now,
                'last_opened_at' => $now,
                'open_count' => $log->open_count + 1,
            ])->save();
        }

        return response(base64_decode(self::PIXEL), 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * Liste des e-mails envoyés (admin).
     *
     * Filtres :
     * ?status=sent|pending   envoyé / non envoyé
     * ?opened=1|0            ouvert / non ouvert (parmi les envoyés)
     * ?audience=client|vendeur|admin
     * ?q=texte               nom ou email du destinataire, n° de commande
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:sent,pending,failed'],
            'opened' => ['nullable', 'boolean'],
            'audience' => ['nullable', 'in:client,vendeur,admin'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = EmailLog::query()
            ->with('user:id,name,role')
            ->latest('id');

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (array_key_exists('opened', $validated) && $validated['opened'] !== null) {
            $validated['opened']
                ? $query->whereNotNull('opened_at')
                : $query->where('status', EmailLog::SENT)->whereNull('opened_at');
        }

        if (!empty($validated['audience'])) {
            $query->where('audience', $validated['audience']);
        }

        if (!empty($validated['q'])) {
            $search = $validated['q'];

            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%"));

                if (ctype_digit(ltrim($search, '#'))) {
                    $q->orWhere('order_id', (int) ltrim($search, '#'));
                }
            });
        }

        return response()->json([
            'stats' => $this->stats(),
            'emails' => $query->paginate($validated['per_page'] ?? 20),
        ]);
    }

    /**
     * Compteurs globaux.
     */
    private function stats(): array
    {
        $sent = EmailLog::where('status', EmailLog::SENT)->count();
        $opened = EmailLog::where('status', EmailLog::SENT)->whereNotNull('opened_at')->count();

        return [
            'total' => EmailLog::count(),
            'sent' => $sent,
            'not_sent' => EmailLog::where('status', '!=', EmailLog::SENT)->count(),
            'opened' => $opened,
            'not_opened' => $sent - $opened,
            'open_rate' => $sent > 0 ? round($opened / $sent * 100, 1) : 0,
        ];
    }
}
