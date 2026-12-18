<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\MobileMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Paiement Mobile Money d'une commande par son client, et notifications du fournisseur. */
class PaymentController extends Controller
{
    /** Lance le paiement : le client valide ensuite sur son téléphone. */
    public function pay(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        $data = $request->validate([
            'operator' => ['required', Rule::in(array_keys(config('payments.operators')))],
            'phone' => ['required', 'string', 'max:30'],
        ], ['operator.required' => 'Choisissez MTN ou Airtel.', 'phone.required' => 'Indiquez le numéro Mobile Money à débiter.']);
        abort_if($order->status !== 'pending' && $order->payment_status !== 'paid', 422, 'Cette commande ne peut plus être payée.');
        $payment = MobileMoney::start($order, $request->user(), $data['operator'], $data['phone']);

        return response()->json(['payment' => $this->row($payment), 'message' => $payment->status === 'failed' ? $payment->failure_reason : null], $payment->status === 'failed' ? 422 : 201);
    }

    /** Dernière tentative de la commande, à jour. Interrogé toutes les quelques secondes pendant l'attente. */
    public function status(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        $payment = Payment::where('order_id', $order->id)->latest('id')->first();

        return response()->json([
            'payment' => $payment ? $this->row(MobileMoney::refresh($payment)) : null,
            'order' => $order->fresh()->only(['id', 'payment_method', 'payment_status', 'paid_at']),
            'amount' => MobileMoney::amount($order),
            'test' => config('payments.driver') === 'fake',
            'cancel_at' => $order->status === 'pending' && $order->awaitingPayment() ? $order->created_at->addMinutes((int) config('payments.order_timeout_minutes')) : null,
        ]);
    }

    /** Mode test uniquement : répond à la place du téléphone du client. */
    public function simulate(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        $data = $request->validate(['accepted' => ['required', 'boolean']]);
        $payment = Payment::where('order_id', $order->id)->where('status', 'pending')->latest('id')->firstOrFail();
        MobileMoney::simulate($payment, $data['accepted']);

        return response()->json(['payment' => $this->row($payment->fresh())]);
    }

    /** Notification du fournisseur : rien n'est lu avant la vérification de la signature. */
    public function webhook(Request $request): JsonResponse
    {
        if (!MobileMoney::configured() || !MobileMoney::gateway()->verify($request)) {
            return response()->json(['message' => 'Signature invalide.'], 401);
        }
        $event = MobileMoney::gateway()->parse($request);

        return response()->json(['received' => true, 'used' => $event !== null && MobileMoney::notified($event)]);
    }

    private function row(Payment $p): array
    {
        return [...$p->only(['id', 'operator', 'amount', 'currency', 'status', 'failure_reason', 'paid_at', 'created_at']),
            'phone' => \App\Support\PhoneNumber::display($p->phone), 'expires_at' => $p->created_at->addMinutes((int) config('payments.timeout_minutes'))];
    }
}
