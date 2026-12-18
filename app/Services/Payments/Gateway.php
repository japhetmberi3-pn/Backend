<?php

namespace App\Services\Payments;

use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * Connecteur d'un fournisseur de paiement Mobile Money (agrégateur).
 * Pour brancher un vrai fournisseur : une classe qui implémente ce contrat, déclarée dans MobileMoney::gateway().
 */
interface Gateway
{
    /**
     * Demande de paiement : le client reçoit une invite sur son téléphone.
     *
     * @return array{provider_reference: ?string, status: 'pending'|'success'|'failed', reason?: ?string}
     */
    public function initiate(Payment $payment): array;

    /**
     * État chez le fournisseur (quand la notification tarde).
     *
     * @return array{status: 'pending'|'success'|'failed', reason?: ?string}
     */
    public function check(Payment $payment): array;

    /** La notification vient bien du fournisseur (signature). */
    public function verify(Request $request): bool;

    /**
     * Lecture d'une notification vérifiée.
     *
     * @return array{reference: string, status: 'pending'|'success'|'failed', reason?: ?string}|null
     */
    public function parse(Request $request): ?array;
}
