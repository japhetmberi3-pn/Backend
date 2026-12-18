<?php

namespace App\Services\Sms;

/** Connecteur d'un fournisseur de SMS : une classe « NomGateway » par fournisseur. */
interface SmsGateway
{
    /**
     * @param  string  $to  numéro international sans « + » (242061234567)
     * @return string|null identifiant du message chez le fournisseur
     */
    public function send(string $to, string $text, string $sender): ?string;
}
