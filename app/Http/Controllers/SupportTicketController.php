<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Services\SupportDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Assistance côté site : l'utilisateur connecté (client ou pharmacien) ouvre et suit SES demandes. */
class SupportTicketController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'tickets' => SupportTicket::where('user_id', $request->user()->id)->latest('last_message_at')->limit(50)->get()->map(fn ($t) => SupportDesk::forRequester($t)),
            'categories' => SupportTicket::CATEGORIES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $ticket = SupportDesk::open($request->validate(SupportDesk::createRules()), [
            'user_id' => $user->id, 'shop_id' => $user->shop?->id, 'requester_name' => $user->name, 'requester_email' => $user->email,
        ]);

        return response()->json(['message' => "Demande {$ticket->reference} envoyée : le support vous répondra ici.", 'ticket' => SupportDesk::forRequester($ticket->load('messages'))], 201);
    }

    public function show(Request $request, int $ticket): JsonResponse
    {
        return response()->json(['ticket' => SupportDesk::forRequester($this->own($request, $ticket)->load('messages'))]);
    }

    public function reply(Request $request, int $ticket): JsonResponse
    {
        $t = $this->own($request, $ticket);
        SupportDesk::requesterReply($t, $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']])['body'], $request->user()->name);

        return response()->json(['message' => 'Message envoyé.', 'ticket' => SupportDesk::forRequester($t->fresh('messages'))]);
    }

    /** Ticket de l'utilisateur connecté uniquement (sinon 404). */
    private function own(Request $request, int $id): SupportTicket
    {
        return SupportTicket::where('user_id', $request->user()->id)->findOrFail($id);
    }
}
