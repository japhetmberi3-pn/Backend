<?php

namespace App\Services\Payments;

use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * Faux fournisseur, pour essayer le parcours en local sans compte. Rien n'est validé tout seul :
 * le paiement reste en attente jusqu'à la simulation « validé / refusé » (bouton de test sur la commande)
 * ou l'expiration. Un numéro qui finit par 0000 simule un refus immédiat (solde insuffisant).
 */
class FakeGateway implements Gateway
{
    public function initiate(Payment $payment): array
    {
        return ['provider_reference' => 'FAKE-' . strtoupper(substr($payment->reference, 0, 8)), 'status' => 'pending'];
    }

    public function check(Payment $payment): array
    {
        return str_ends_with($payment->phone, '0000') ? ['status' => 'failed', 'reason' => 'Solde insuffisant.'] : ['status' => 'pending'];
    }

    public function verify(Request $request): bool
    {
        $secret = (string) config('payments.webhook_secret');

        return $secret !== '' && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Signature'));
    }

    public function parse(Request $request): ?array
    {
        $ref = $request->input('reference');

        return is_string($ref) ? ['reference' => $ref, 'status' => (string) $request->input('status'), 'reason' => $request->input('reason'), 'amount' => $request->input('amount')] : null;
    }
}
