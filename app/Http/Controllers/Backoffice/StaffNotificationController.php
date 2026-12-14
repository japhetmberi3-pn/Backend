<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffNotification;
use App\Models\Backoffice\StaffPushSubscription;
use App\Services\StaffNotifier;
use App\Services\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Cloche du back-office et alertes sur l'appareil du membre connecté. */
class StaffNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['unread' => ['nullable', 'boolean'], 'limit' => ['nullable', 'integer', 'between:1,100']]);
        $base = StaffNotification::where('staff_user_id', $request->user()->id);

        return response()->json([
            'notifications' => (clone $base)->when($f['unread'] ?? false, fn ($q) => $q->whereNull('read_at'))->latest('id')->limit($f['limit'] ?? 50)->get(),
            'unread_count' => (clone $base)->whereNull('read_at')->count(),
            'total' => (clone $base)->count(),
        ]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        StaffNotification::where('staff_user_id', $request->user()->id)->whereKey($id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function readAll(Request $request): JsonResponse
    {
        StaffNotification::where('staff_user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'Toutes les notifications sont lues.']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        StaffNotification::where('staff_user_id', $request->user()->id)->whereKey($id)->delete();

        return response()->json(['ok' => true]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['categories' => StaffNotifier::preferences($request->user())]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate(['push' => ['required', 'array'], 'push.*' => ['boolean']]);
        $allowed = array_column(StaffNotifier::preferences($request->user()), 'key');
        $unknown = array_diff(array_keys($data['push']), $allowed);
        abort_if($unknown !== [], 422, 'Catégorie inconnue : ' . implode(', ', $unknown));

        $user = $request->user();
        $prefs = (array) ($user->notification_preferences ?? []);
        foreach ($data['push'] as $key => $on) {
            $prefs[$key] = ['push' => (bool) $on];
        }
        $user->forceFill(['notification_preferences' => $prefs])->save();

        return response()->json(['categories' => StaffNotifier::preferences($user)]);
    }

    public function key(): JsonResponse
    {
        return response()->json(['public_key' => WebPush::publicKey(), 'enabled' => WebPush::configured()]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        abort_unless(WebPush::configured(), 503, 'Les notifications sur l’appareil ne sont pas encore activées sur le serveur.');
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000', 'url:https'],
            'keys.p256dh' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'keys.auth' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'device' => ['nullable', 'string', 'max:120'],
        ]);
        abort_if(strlen(WebPush::b64d(rtrim($data['keys']['p256dh'], '='))) !== 65 || strlen(WebPush::b64d(rtrim($data['keys']['auth'], '='))) !== 16, 422, 'Abonnement invalide.');

        StaffPushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            ['staff_user_id' => $request->user()->id, 'endpoint' => $data['endpoint'], 'p256dh' => rtrim($data['keys']['p256dh'], '='), 'auth' => rtrim($data['keys']['auth'], '='), 'device' => $data['device'] ?? null],
        );

        return response()->json(['message' => 'Alertes activées sur cet appareil.'], 201);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        StaffPushSubscription::where('staff_user_id', $request->user()->id)->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();

        return response()->json(['message' => 'Alertes désactivées sur cet appareil.']);
    }

    public function test(Request $request): JsonResponse
    {
        abort_unless(WebPush::configured(), 503, 'Les notifications sur l’appareil ne sont pas encore activées sur le serveur.');
        $subs = StaffPushSubscription::where('staff_user_id', $request->user()->id)->get();
        abort_if($subs->isEmpty(), 422, 'Aucun appareil abonné : activez d’abord les alertes.');
        \Illuminate\Support\defer(function () use ($subs) {
            foreach ($subs as $sub) {
                WebPush::send($sub, ['title' => 'Back-office PharmaConnect', 'body' => 'Les alertes fonctionnent sur cet appareil.', 'url' => '/admin/mes-notifications', 'tag' => 'bo-test']);
            }
        });

        return response()->json(['message' => 'Alerte d’essai envoyée.']);
    }
}
