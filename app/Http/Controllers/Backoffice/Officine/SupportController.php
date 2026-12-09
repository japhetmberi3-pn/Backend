<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Models\SupportTicket;
use App\Services\SupportDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Assistance de l'officine : l'équipe de la pharmacie contacte MUZAYA et suit ses demandes. */
class SupportController extends OfficineController
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'tickets' => SupportTicket::where('shop_id', $this->shopId($request))->latest('last_message_at')->limit(100)->get()->map(fn ($t) => SupportDesk::forRequester($t)),
            'categories' => SupportTicket::CATEGORIES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $staff = $request->user();
        $ticket = SupportDesk::open($request->validate(SupportDesk::createRules()), [
            'shop_id' => $this->shopId($request), 'staff_user_id' => $staff->id,
            'requester_name' => $staff->name . ' (' . $this->shop($request)->name . ')', 'requester_email' => $staff->email,
        ]);

        return response()->json(['message' => "Demande {$ticket->reference} envoyée à l’assistance MUZAYA.", 'ticket' => SupportDesk::forRequester($ticket->load('messages'))], 201);
    }

    public function show(Request $request, int $shop, int $ticket): JsonResponse
    {
        return response()->json(['ticket' => SupportDesk::forRequester($this->find($request, $ticket)->load('messages'))]);
    }

    public function reply(Request $request, int $shop, int $ticket): JsonResponse
    {
        $t = $this->find($request, $ticket);
        SupportDesk::requesterReply($t, $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']])['body'], $request->user()->name);

        return response()->json(['message' => 'Message envoyé.']);
    }

    /** Ticket de CETTE pharmacie (sinon 404). */
    private function find(Request $request, int $id): SupportTicket
    {
        return SupportTicket::where('shop_id', $this->shopId($request))->findOrFail($id);
    }
}
