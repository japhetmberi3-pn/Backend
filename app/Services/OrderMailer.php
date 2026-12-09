<?php

namespace App\Services;

use App\Mail\OrderPlacedMail;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\PendingEmail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Envoi des e-mails de commande, sans jamais en perdre :
 * un envoi qui échoue est conservé dans pending_emails
 * puis renvoyé par retryPending().
 */
class OrderMailer
{
    /**
     * Envoie le mail tout de suite ; en cas d'échec, le met en attente.
     * Retourne true si le mail est parti.
     */
    public function send(Order $order, User $user, string $audience): bool
    {
        // E-mails de commande désactivés dans les Paramètres : rien n'est envoyé ni mis en attente.
        if (!\App\Services\Settings::bool('order_emails_enabled')) {
            return false;
        }
        $log = $this->logFor($order, $user, $audience);

        try {
            $this->deliver($order, $user, $audience, $log);
            $this->markSent($log);

            return true;
        } catch (\Throwable $e) {
            report($e);

            $this->markFailed($log, $e);

            $pending = PendingEmail::firstOrNew([
                'order_id' => $order->id,
                'user_id' => $user->id,
            ]);

            $pending->audience = $audience;
            $pending->attempts = $pending->exists ? $pending->attempts + 1 : 1;
            $pending->last_error = Str::limit($e->getMessage(), 1000);
            $pending->save();

            return false;
        }
    }

    /**
     * Renvoie les mails en attente (les plus anciens d'abord).
     *
     * @return array{sent: int, remaining: int}
     */
    public function retryPending(int $limit = 50): array
    {
        $sent = 0;

        // Verrou : évite qu'un mail parte deux fois si deux renvois
        // se lancent en même temps (Dashboard + planificateur).
        Cache::lock('pending-emails-retry', 300)->get(function () use ($limit, &$sent) {
            $pendings = PendingEmail::with(['order', 'user'])
                ->oldest()
                ->limit($limit)
                ->get();

            foreach ($pendings as $pending) {
                // Commande ou utilisateur supprimé : plus rien à envoyer.
                if (!$pending->order || !$pending->user?->email) {
                    EmailLog::where('order_id', $pending->order_id)
                        ->where('user_id', $pending->user_id)
                        ->update(['status' => EmailLog::FAILED]);

                    $pending->delete();
                    continue;
                }

                $log = $this->logFor($pending->order, $pending->user, $pending->audience);

                try {
                    $this->deliver($pending->order, $pending->user, $pending->audience, $log);
                    $this->markSent($log);
                    $pending->delete();
                    $sent++;
                } catch (\Throwable $e) {
                    $this->markFailed($log, $e);

                    $pending->increment('attempts', 1, [
                        'last_error' => Str::limit($e->getMessage(), 1000),
                    ]);

                    // Gmail toujours indisponible : inutile d'essayer les suivants.
                    break;
                }
            }
        });

        return [
            'sent' => $sent,
            'remaining' => PendingEmail::count(),
        ];
    }

    public function pendingCount(): int
    {
        return PendingEmail::count();
    }

    /**
     * Suivi de l'e-mail (un seul par commande et par destinataire).
     */
    private function logFor(Order $order, User $user, string $audience): EmailLog
    {
        $log = EmailLog::firstOrCreate(
            ['order_id' => $order->id, 'user_id' => $user->id],
            ['email' => $user->email, 'audience' => $audience, 'status' => EmailLog::PENDING]
        );

        // Adresse à jour au moment du (re)envoi.
        if ($log->email !== $user->email) {
            $log->update(['email' => $user->email]);
        }

        return $log;
    }

    private function markSent(EmailLog $log): void
    {
        $log->update([
            'status' => EmailLog::SENT,
            'sent_at' => now(),
            'attempts' => $log->attempts + 1,
            'last_error' => null,
        ]);
    }

    private function markFailed(EmailLog $log, \Throwable $e): void
    {
        $log->update([
            'status' => EmailLog::PENDING,
            'attempts' => $log->attempts + 1,
            'last_error' => Str::limit($e->getMessage(), 1000),
        ]);
    }

    private function deliver(Order $order, User $user, string $audience, EmailLog $log): void
    {
        Mail::to($user->email, $user->name)
            ->send(new OrderPlacedMail($order, $user, $audience, $log->trackingUrl()));
    }
}
