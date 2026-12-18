<?php

namespace App\Services\Sms;

use App\Models\Order;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Services\Settings;
use App\Support\AppContext;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * SMS aux clients PharmaConnect pour les moments qui comptent : commande disponible, en route
 * (avec le code de remise), annulée, paiement confirmé. Un SMS par événement et par commande.
 * Textes sans ê, ô, ç… : ils tiennent ainsi dans un seul SMS (alphabet GSM).
 */
class Sms
{
    public static function configured(): bool
    {
        $driver = (string) config('sms.driver');

        return $driver !== '' && $driver !== 'none' && class_exists(self::gatewayClass($driver));
    }

    /** Statut de commande changé : appelé par le modèle Order. */
    public static function orderChanged(Order $order): void
    {
        $text = match (true) {
            $order->status === 'shipped' && $order->order_type === 'delivery' => "votre commande {$order->tracking_number} est en route. Code à donner au livreur : {$order->delivery_code}.",
            $order->status === 'shipped' => "votre commande {$order->tracking_number} est disponible" . (($shop = self::shopName($order)) ? " chez {$shop}" : '') . '. Présentez ce SMS au comptoir.',
            $order->status === 'cancelled' => "votre commande {$order->tracking_number} a été annulée. Détails sur " . self::link($order),
            default => null,
        };
        if ($text) {
            self::toClient($order, "order_{$order->status}", $text);
        }
    }

    public static function paid(Payment $payment): void
    {
        $order = $payment->order;
        if ($order) {
            self::toClient($order, 'paid', 'paiement de ' . number_format($payment->amount, 0, ',', ' ') . " FCFA confirmé pour la commande {$order->tracking_number}. Merci !");
        }
    }

    /** Ordonnance refusée : sans le motif (donnée de santé), lisible sur la commande. */
    public static function prescriptionRejected(Order $order): void
    {
        self::toClient($order, 'prescription_rejected', "l'ordonnance de votre commande {$order->tracking_number} n'a pas été acceptée par la pharmacie. Détails sur " . self::link($order));
    }

    private static function toClient(Order $order, string $event, string $text): void
    {
        if (!AppContext::isPharma() || !self::configured() || !Settings::bool('sms_enabled')) {
            return;
        }
        // Le numéro de la commande, sinon celui qui a payé par Mobile Money.
        $to = PhoneNumber::normalize($order->phone)
            ?? Payment::where('order_id', $order->id)->where('status', 'success')->value('phone');
        if (!$to) {
            return;
        }
        $body = Str::limit(Settings::get('platform_name', 'PharmaConnect') . ' : ' . $text, 470, '');
        try {
            $sms = SmsMessage::create(['user_id' => $order->user_id, 'order_id' => $order->id, 'event' => $event, 'to' => $to, 'body' => $body,
                'provider' => (string) config('sms.driver'), 'status' => 'failed']);
        } catch (UniqueConstraintViolationException) {
            return; // déjà envoyé pour cet événement
        }
        try {
            $id = app(self::gatewayClass((string) config('sms.driver')))->send($to, $body, (string) config('sms.sender'));
            $sms->update(['status' => 'sent', 'provider_id' => $id]);
        } catch (\Throwable $e) {
            $sms->update(['error' => Str::limit($e->getMessage(), 250, '')]);
            report($e);
        }
    }

    private static function shopName(Order $order): ?string
    {
        return $order->items()->with('product.shop:id,name')->first()?->product?->shop?->name;
    }

    private static function link(Order $order): string
    {
        return rtrim((string) config('pharma.frontend_url'), '/') . "/commandes/{$order->id}";
    }

    private static function gatewayClass(string $driver): string
    {
        return __NAMESPACE__ . '\\' . Str::studly($driver) . 'Gateway';
    }
}
