<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Services\Pbx;
use App\Support\AppContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Standard téléphonique de l'entreprise : événements d'appel et nom de l'appelant. Rien n'est lu sans le jeton. */
class PbxWebhookController extends Controller
{
    public function event(Request $request): JsonResponse
    {
        abort_unless(Pbx::verify($request), 401, 'Jeton invalide.');
        AppContext::use(AppContext::BACKOFFICE);

        return response()->json(['received' => true, 'used' => Pbx::handle($request->except('token'))]);
    }

    public function lookup(Request $request): JsonResponse
    {
        abort_unless(Pbx::verify($request), 401, 'Jeton invalide.');
        AppContext::use(AppContext::BACKOFFICE);

        return response()->json(Pbx::lookup((string) ($request->query('number') ?? $request->query('from') ?? '')));
    }
}
