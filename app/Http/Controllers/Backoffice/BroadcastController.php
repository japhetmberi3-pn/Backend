<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Broadcast;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\BroadcastNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/**
 * Notifications (MUZAYA) : annonces envoyées aux pharmacies et utilisateurs de PharmaConnect,
 * dans l'application (page Notifications) et, en option, par e-mail.
 */
class BroadcastController extends Controller
{
    /** Au-delà, l'e-mail n'est pas proposé (envoi synchrone) : l'annonce part dans l'application. */
    public const MAX_EMAILS = 300;

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            ...Broadcast::latest()->paginate(20)->toArray(),
            'audiences' => Broadcast::AUDIENCES,
            'max_emails' => self::MAX_EMAILS,
        ]);
    }

    /** Nombre de destinataires avant envoi. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate($this->audienceRules());

        return response()->json(['recipients' => $this->recipients($data)->count()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:150'],
            'message' => ['required', 'string', 'min:5', 'max:3000'],
            'email' => ['sometimes', 'boolean'],
            ...$this->audienceRules(),
        ]);
        $users = $this->recipients($data)->get();
        abort_if($users->isEmpty(), 422, 'Aucun destinataire pour cette audience.');
        $email = ($data['email'] ?? false) && $users->count() <= self::MAX_EMAILS;

        $broadcast = Broadcast::create([
            'title' => $data['title'], 'message' => $data['message'], 'audience' => $data['audience'], 'shop_id' => $data['shop_id'] ?? null,
            'email' => $email, 'recipients' => $users->count(), 'sent_by' => $request->user()->name,
        ]);
        Notification::send($users, new BroadcastNotification($broadcast, $email));
        $broadcast->update(['emails_sent' => $email ? $users->whereNotNull('email')->count() : 0]);
        StaffAuditLog::record('broadcast.sent', $broadcast, null, ['audience' => $data['audience'], 'destinataires' => $users->count()], null, $data['title']);

        $note = ($data['email'] ?? false) && !$email ? ' (trop de destinataires pour l’e-mail : envoyée dans l’application seulement)' : '';

        return response()->json(['message' => "Annonce envoyée à {$users->count()} destinataire(s){$note}.", 'broadcast' => $broadcast], 201);
    }

    private function audienceRules(): array
    {
        return [
            'audience' => ['required', Rule::in(array_keys(Broadcast::AUDIENCES))],
            'shop_id' => ['required_if:audience,pharmacy', 'nullable', 'integer', 'exists:shops,id'],
        ];
    }

    /** Comptes actifs (non suspendus) visés par l'audience. */
    private function recipients(array $data)
    {
        $active = User::whereNull('suspended_at');
        $owners = fn ($shops) => (clone $active)->whereIn('id', $shops->pluck('user_id'));

        return match ($data['audience']) {
            'pharmacies' => $owners(Shop::where('account_status', 'active')),
            'certified' => $owners(Shop::where('account_status', 'active')->whereNotNull('certified_at')),
            'subscribed' => $owners(Shop::whereIn('id', Subscription::where('status', 'active')->pluck('shop_id'))),
            'clients' => (clone $active)->where('role', 'client'),
            'everyone' => (clone $active)->whereIn('role', ['client', 'vendeur', 'seller']),
            'pharmacy' => $owners(Shop::whereKey($data['shop_id'] ?? 0)),
        };
    }
}
