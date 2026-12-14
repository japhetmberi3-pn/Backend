<?php

namespace App\Services;

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Validation\Rule;

/** Règles communes aux tickets d'assistance (création, réponses du demandeur). */
class SupportDesk
{
    public static function createRules(): array
    {
        return [
            'subject' => ['required', 'string', 'min:4', 'max:200'],
            'category' => ['required', Rule::in(array_keys(SupportTicket::CATEGORIES))],
            'priority' => ['nullable', Rule::in(['basse', 'normale', 'haute'])], // « urgente » : réservée à MUZAYA
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ];
    }

    public static function open(array $data, array $requester): SupportTicket
    {
        $ticket = SupportTicket::create($requester + [
            'subject' => $data['subject'], 'category' => $data['category'], 'priority' => $data['priority'] ?? 'normale',
            'status' => 'open', 'last_message_at' => now(),
        ]);
        SupportMessage::create(['ticket_id' => $ticket->id, 'author_type' => 'requester', 'author_name' => $requester['requester_name'], 'body' => $data['message']]);

        StaffNotifier::toPlatform('support.manage', 'support', "Nouvelle demande {$ticket->reference}", "{$requester['requester_name']} : {$ticket->subject}", '/admin/support?ticket=' . $ticket->id);

        return $ticket;
    }

    /** Réponse du demandeur : un ticket résolu est rouvert, un ticket fermé ne l'est plus. */
    public static function requesterReply(SupportTicket $ticket, string $body, string $author): void
    {
        abort_if($ticket->status === 'closed', 422, 'Ce ticket est fermé : ouvrez une nouvelle demande.');
        SupportMessage::create(['ticket_id' => $ticket->id, 'author_type' => 'requester', 'author_name' => $author, 'body' => $body]);
        $ticket->update(['status' => in_array($ticket->status, ['resolved', 'waiting'], true) ? 'open' : $ticket->status, 'last_message_at' => now(), 'resolved_at' => null]);

        // Le responsable du ticket s'il y en a un, sinon toute l'équipe d'assistance.
        $title = "Réponse sur {$ticket->reference}";
        $text = "{$author} : " . \Illuminate\Support\Str::limit($body, 140);
        $ticket->assigned_to
            ? StaffNotifier::toStaff((int) $ticket->assigned_to, 'support', $title, $text, '/admin/support?ticket=' . $ticket->id)
            : StaffNotifier::toPlatform('support.manage', 'support', $title, $text, '/admin/support?ticket=' . $ticket->id);
    }

    /** Vue du demandeur (sans notes internes). */
    public static function forRequester(SupportTicket $t): array
    {
        return [
            ...$t->only(['id', 'reference', 'subject', 'category', 'priority', 'status', 'assigned_name', 'created_at', 'last_message_at', 'resolved_at']),
            'category_label' => SupportTicket::CATEGORIES[$t->category] ?? $t->category,
            'messages' => $t->relationLoaded('messages') ? $t->publicThread() : null,
        ];
    }
}
