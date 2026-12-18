<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /** ?unread=1 : non lues seulement ; ?limit=10 : les plus récentes (panneau de la cloche). */
    public function index(Request $request)
    {
        $v = $request->validate(['unread' => ['nullable', 'boolean'], 'limit' => ['nullable', 'integer', 'min:1', 'max:200']]);
        $notifications = $request->user()
            ->notifications()
            ->when($v['unread'] ?? false, fn ($q) => $q->whereNull('read_at'))
            ->latest()
            ->limit($v['limit'] ?? 200)
            ->get();

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $request->user()->unreadNotifications()->count(),
            'total' => $request->user()->notifications()->count(),
        ]);
    }

    /** Réglages des alertes sur l'appareil, par catégorie. */
    public function preferences(Request $request)
    {
        return response()->json(['categories' => \App\Services\NotificationPreferences::for($request->user())]);
    }

    public function updatePreferences(Request $request)
    {
        $keys = array_keys(\App\Services\NotificationPreferences::CATEGORIES);
        $v = $request->validate(['push' => ['required', 'array'], 'push.*' => ['boolean']]);
        abort_if(array_diff(array_keys($v['push']), $keys) !== [], 422, 'Catégorie inconnue.');
        \App\Services\NotificationPreferences::update($request->user(), $v['push']);

        return response()->json([
            'message' => 'Réglages enregistrés.',
            'categories' => \App\Services\NotificationPreferences::for($request->user()->fresh()),
        ]);
    }

    public function markAsRead(Request $request, string $id)
    {
        $notification = $request->user()
            ->notifications()
            ->where('id', $id)
            ->firstOrFail();

        $notification->markAsRead();

        return response()->json([
            'message' => 'Notification marquée comme lue.',
        ]);
    }

    public function markAllAsRead(Request $request)
    {
        $request->user()
            ->unreadNotifications
            ->markAsRead();

        return response()->json([
            'message' => 'Toutes les notifications ont été marquées comme lues.',
        ]);
    }

    /** Supprime toutes les notifications (?read=1 : seulement celles déjà lues). */
    public function destroyAll(Request $request)
    {
        $count = $request->user()->notifications()->when($request->boolean('read'), fn ($q) => $q->whereNotNull('read_at'))->delete();

        return response()->json(['message' => $count ? "{$count} notification" . ($count > 1 ? 's supprimées.' : ' supprimée.') : 'Rien à supprimer.']);
    }

    public function destroy(Request $request, string $id)
    {
        $notification = $request->user()
            ->notifications()
            ->where('id', $id)
            ->firstOrFail();

        $notification->delete();

        return response()->json([
            'message' => 'Notification supprimée.',
        ]);
    }
}