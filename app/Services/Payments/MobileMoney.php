<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Paiement Mobile Money d'une commande : demande au fournisseur, suivi, notification.
 * Chaque changement d'état est rejouable (notifications en double ou dans le désordre).
 */
class MobileMoney
{
    /** Un fournisseur est branché (le faux seulement en local). */
    public static function configured(): bool
    {
        $driver = (string) config('payments.driver');

        return match ($driver) {
            'none', '' => false,
            'fake' => app()->environment('local', 'testing'),
            default => class_exists(self::gatewayClass($driver)),
        };
    }

    public static function gateway(): Gateway
    {
        $driver = (string) config('payments.driver');
        abort_unless(self::configured(), 503, 'Le paiement Mobile Money n’est pas disponible pour le moment.');

        return app(self::gatewayClass($driver));
    }

    private static function gatewayClass(string $driver): string
    {
        return __NAMESPACE__ . '\\' . Str::studly($driver) . 'Gateway';
    }

    /** Montant à payer : articles − remise du code promo + frais de livraison. */
    public static function amount(Order $order): float
    {
        $items = (float) $order->items()->sum(DB::raw('price * quantity'));

        $items = max(0, $items - (float) ($order->discount ?? 0));

        return round($items + ($order->order_type === 'delivery' ? (float) ($order->delivery_fee ?? 0) : 0), 2);
    }

    /** Nouvelle demande de paiement pour la commande. */
    public static function start(Order $order, User $by, string $operator, string $phone): Payment
    {
        abort_if($order->payment_status === 'paid', 422, 'Cette commande est déjà payée.');
        abort_if($order->status === 'cancelled', 422, 'Cette commande est annulée.');
        abort_unless($order->payment_method === 'mobile_money', 422, 'Cette commande se règle à la remise.');
        $number = PhoneNumber::normalize($phone);
        abort_unless($number && str_starts_with($number, '242') && strlen($number) === 12, 422, 'Numéro Mobile Money invalide (ex. 06 123 45 67).');
        abort_if(Payment::where('order_id', $order->id)->where('status', 'pending')->where('created_at', '>', self::deadline())->exists(), 422, 'Un paiement est déjà en cours : validez-le sur votre téléphone.');

        $gateway = self::gateway();
        $payment = Payment::create([
            'order_id' => $order->id, 'user_id' => $by->id, 'provider' => (string) config('payments.driver'), 'operator' => $operator, 'phone' => $number,
            'amount' => self::amount($order), 'reference' => (string) Str::uuid(), 'status' => 'pending',
        ]);
        $result = rescue(fn () => $gateway->initiate($payment), ['status' => 'failed', 'reason' => 'Le service de paiement ne répond pas. Réessayez dans un instant.'], report: true);
        $payment->update(['provider_reference' => $result['provider_reference'] ?? null]);
        self::settle($payment, $result['status'], $result['reason'] ?? null);

        return $payment->fresh();
    }

    /** État à jour : interroge le fournisseur si la notification n'est pas encore arrivée. */
    public static function refresh(Payment $payment): Payment
    {
        if ($payment->status !== 'pending') {
            return $payment;
        }
        if ($payment->created_at->lt(self::deadline())) {
            self::settle($payment, 'expired', 'Paiement non validé à temps.');

            return $payment->fresh();
        }
        if (self::configured()) {
            $result = rescue(fn () => self::gateway()->check($payment), ['status' => 'pending'], report: true);
            self::settle($payment, $result['status'], $result['reason'] ?? null, $result['amount'] ?? null);
        }

        return $payment->fresh();
    }

    /** Notification du fournisseur, déjà vérifiée. */
    public static function notified(array $event): bool
    {
        $payment = Payment::where('reference', $event['reference'] ?? '')->first();
        if (!$payment) {
            return false;
        }
        self::settle($payment, $event['status'] ?? 'pending', $event['reason'] ?? null, $event['amount'] ?? null);

        return true;
    }

    /**
     * Applique un état. Un paiement réussi n'est jamais défait par une notification tardive.
     * $amount : montant confirmé par le fournisseur ; s'il diffère du montant demandé, le paiement est refusé.
     */
    public static function settle(Payment $payment, string $status, ?string $reason = null, int|float|string|null $amount = null): void
    {
        if (!in_array($status, ['success', 'failed', 'expired'], true)) {
            return;
        }
        if ($status === 'success' && $amount !== null && abs((float) $amount - (float) $payment->amount) > 0.01) {
            report(new \RuntimeException("Paiement {$payment->reference} : montant reçu {$amount} au lieu de {$payment->amount}."));
            [$status, $reason] = ['failed', 'Montant reçu différent du montant de la commande.'];
        }
        $paid = DB::connection($payment->getConnectionName())->transaction(function () use ($payment, $status, $reason) {
            $p = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if ($p->status !== 'pending') {
                return false;
            }
            $p->update(['status' => $status, 'failure_reason' => $status === 'success' ? null : mb_substr((string) ($reason ?? 'Paiement refusé.'), 0, 255), 'paid_at' => $status === 'success' ? now() : null]);
            if ($status !== 'success') {
                return false;
            }
            $order = Order::whereKey($p->order_id)->lockForUpdate()->first();
            // Commande annulée entre-temps (délai dépassé) : l'argent est à rembourser, pas la commande à relancer.
            if ($order && $order->status === 'cancelled') {
                report(new \RuntimeException("Paiement {$p->reference} reçu pour la commande annulée #{$order->id} : à rembourser."));

                return false;
            }
            if ($order && $order->payment_status !== 'paid') {
                $order->forceFill(['payment_status' => 'paid', 'paid_at' => now()])->save();
            }

            return true;
        });
        if ($paid) {
            $order = $payment->order()->first();
            rescue(fn () => app(\App\Http\Controllers\OrderController::class)->announce($order), report: true);
            rescue(fn () => $order?->user?->notify(new \App\Notifications\OrderPaidNotification($order)), report: true);
            rescue(fn () => \App\Services\Sms\Sms::paid($payment->fresh()), report: true);
        }
    }

    /** Commandes Mobile Money jamais payées dans le délai : annulées, stock rendu. */
    public static function cancelUnpaid(): int
    {
        $n = 0;
        Order::where('payment_method', 'mobile_money')->where('payment_status', '!=', 'paid')->where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes((int) config('payments.order_timeout_minutes')))
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', 'pending')->where('created_at', '>', self::deadline()))
            ->chunkById(100, function ($orders) use (&$n) {
                foreach ($orders as $order) {
                    DB::connection($order->getConnectionName())->transaction(function () use ($order, &$n) {
                        $fresh = Order::lockForUpdate()->find($order->id);
                        if (!$fresh || $fresh->status !== 'pending' || $fresh->payment_status === 'paid') {
                            return;
                        }
                        foreach ($fresh->items as $item) {
                            $product = \App\Models\Product::lockForUpdate()->find($item->product_id);
                            if ($product) {
                                \App\Models\Product::$movementContext = ['reason' => 'expiration', 'note' => 'Commande ' . ($fresh->tracking_number ?? '#' . $fresh->id) . ' non payée'];
                                $product->update(['stock' => $product->stock + $item->quantity]);
                                \App\Models\Product::$movementContext = null;
                            }
                        }
                        $fresh->update(['status' => 'cancelled']);
                        $n++;
                    });
                }
            });

        return $n;
    }

    /** Essais en local (driver fake) : simule la réponse du client sur son téléphone. */
    public static function simulate(Payment $payment, bool $accepted): void
    {
        abort_unless(config('payments.driver') === 'fake' && self::configured(), 404);
        self::settle($payment, $accepted ? 'success' : 'failed', $accepted ? null : 'Paiement refusé sur le téléphone (simulation).', $payment->amount);
    }

    public static function deadline(): \Illuminate\Support\Carbon
    {
        return now()->subMinutes((int) config('payments.timeout_minutes'));
    }
}
