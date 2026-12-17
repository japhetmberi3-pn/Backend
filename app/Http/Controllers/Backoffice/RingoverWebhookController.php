<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Services\CallLog;
use App\Services\Ringover;
use App\Support\AppContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Événements d'appel envoyés par Ringover. Rien n'est lu avant que la signature soit vérifiée. */
class RingoverWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (!Ringover::verify($request)) {
            return response()->json(['message' => 'Signature invalide.'], 401);
        }
        // Ringover n'envoie pas l'en-tête X-App : on choisit nous-mêmes les bases PharmaConnect.
        AppContext::use(AppContext::BACKOFFICE);

        $event = json_decode($request->getContent(), true, 64, JSON_BIGINT_AS_STRING);

        return response()->json(['received' => true, 'used' => is_array($event) && CallLog::handle($event)]);
    }
}
