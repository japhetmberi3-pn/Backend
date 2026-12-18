<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Pour les essais : le SMS est écrit dans storage/logs/laravel.log au lieu d'être envoyé. */
class LogGateway implements SmsGateway
{
    public function send(string $to, string $text, string $sender): ?string
    {
        Log::info("SMS (non envoyé) de {$sender} à +{$to} : {$text}");

        return 'LOG-' . Str::upper(Str::random(8));
    }
}
