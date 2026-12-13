<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Abonnement de l'appareil aux notifications push (activer, désactiver, tester). */
class PushSubscriptionController extends Controller
{
    /** Clé publique VAPID (null : notifications push pas encore configurées sur le serveur). */
    public function key(): JsonResponse
    {
        return response()->json(['public_key' => WebPush::publicKey(), 'enabled' => WebPush::configured()]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(WebPush::configured(), 503, 'Les notifications sur l’appareil ne sont pas encore activées sur le serveur.');
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000', 'url:https'],
            'keys.p256dh' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'keys.auth' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'device' => ['nullable', 'string', 'max:120'],
        ]);
        abort_if(strlen(WebPush::b64d(rtrim($data['keys']['p256dh'], '='))) !== 65 || strlen(WebPush::b64d(rtrim($data['keys']['auth'], '='))) !== 16, 422, 'Abonnement invalide.');

        // Un appareil = un abonnement ; s'il change de compte, il passe au nouveau compte.
        PushSubscription::updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashOf($data['endpoint'])],
            ['user_id' => $request->user()->id, 'endpoint' => $data['endpoint'], 'p256dh' => rtrim($data['keys']['p256dh'], '='), 'auth' => rtrim($data['keys']['auth'], '='), 'device' => $data['device'] ?? null],
        );

        return response()->json(['message' => 'Notifications activées sur cet appareil.', 'devices' => $request->user()->pushSubscriptions()->count()], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        $request->user()->pushSubscriptions()->where('endpoint_hash', PushSubscription::hashOf($data['endpoint']))->delete();

        return response()->json(['message' => 'Notifications désactivées sur cet appareil.']);
    }

    /** Envoie une notification d'essai sur les appareils de l'utilisateur. */
    public function test(Request $request): JsonResponse
    {
        abort_unless(WebPush::configured(), 503, 'Les notifications sur l’appareil ne sont pas encore activées sur le serveur.');
        abort_unless($request->user()->pushSubscriptions()->exists(), 422, 'Aucun appareil abonné : activez d’abord les notifications.');
        WebPush::toUser($request->user(), ['title' => 'PharmaConnect', 'body' => 'Les notifications fonctionnent sur cet appareil.', 'url' => '/notifications', 'tag' => 'test']);

        return response()->json(['message' => 'Notification d’essai envoyée.']);
    }
}
