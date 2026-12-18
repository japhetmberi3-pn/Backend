<?php

/*
 * Paiement en ligne Mobile Money (MTN MoMo, Airtel Money).
 * PAYMENT_DRIVER : none (désactivé), fake (essais en local uniquement) ou le fournisseur choisi
 * une fois son connecteur ajouté dans app/Services/Payments.
 */
return [
    'driver' => env('PAYMENT_DRIVER', 'none'),

    // Délai pour valider le paiement sur le téléphone, après quoi la tentative expire.
    'timeout_minutes' => (int) env('PAYMENT_TIMEOUT_MINUTES', 10),

    // Commande Mobile Money jamais payée : annulée après ce délai (stock rendu).
    'order_timeout_minutes' => (int) env('PAYMENT_ORDER_TIMEOUT_MINUTES', 30),

    // Secret partagé avec le fournisseur pour signer ses notifications (webhooks).
    'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET'),

    'operators' => ['mtn' => 'MTN Mobile Money', 'airtel' => 'Airtel Money'],
];
