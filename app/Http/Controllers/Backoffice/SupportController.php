<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Feedback;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Notifications\SupportReplyNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Support (MUZAYA) : tickets des pharmacies et des utilisateurs — réponses, notes internes,
 * attribution, priorité, statut — et retours envoyés depuis le site (« Donner un retour »).
 */
class SupportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([...SupportTicket::STATUSES, 'pending'])],
            'category' => ['nullable', Rule::in(array_keys(SupportTicket::CATEGORIES))],
            'priority' => ['nullable', Rule::in(SupportTicket::PRIORITIES)],
            'mine' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        $page = SupportTicket::with('shop:id,name')
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('subject', 'like', $like)->orWhere('requester_name', 'like', $like)))
            ->when(($v['status'] ?? null) === 'pending', fn ($q) => $q->whereIn('status', ['open', 'in_progress']))
            ->when(($v['status'] ?? null) && $v['status'] !== 'pending', fn ($q) => $q->where('status', $v['status']))
            ->when($v['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($v['priority'] ?? null, fn ($q, $p) => $q->where('priority', $p))
            ->when($request->boolean('mine'), fn ($q) => $q->where('assigned_to', $request->user()->id))
            ->orderByRaw("CASE priority WHEN 'urgente' THEN 0 WHEN 'haute' THEN 1 WHEN 'normale' THEN 2 ELSE 3 END")
            ->orderByDesc('last_message_at')->paginate($v['per_page'] ?? 25);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($t) => $this->row($t)),
            'counts' => SupportTicket::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'categories' => SupportTicket::CATEGORIES,
            'feedback_new' => Feedback::where('status', 'new')->count(),
        ]);
    }

    public function show(SupportTicket $ticket): JsonResponse
    {
        $ticket->load(['messages', 'shop:id,name']);

        return response()->json(['ticket' => [
            ...$this->row($ticket),
            'requester_email' => $ticket->requester_email,
            'messages' => $ticket->messages->map(fn ($m) => $m->only(['id', 'author_type', 'author_name', 'body', 'internal', 'created_at'])),
        ]]);
    }

    /** Réponse au demandeur, ou note interne (invisible du demandeur). */
    public function reply(Request $request, SupportTicket $ticket): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000'], 'internal' => ['sometimes', 'boolean'], 'status' => ['nullable', Rule::in(SupportTicket::STATUSES)]]);
        $internal = (bool) ($data['internal'] ?? false);
        $staff = $request->user();

        SupportMessage::create(['ticket_id' => $ticket->id, 'author_type' => 'staff', 'author_name' => $staff->name . ' (MUZAYA)', 'body' => $data['body'], 'internal' => $internal]);
        $status = $data['status'] ?? ($internal ? $ticket->status : ($ticket->status === 'open' ? 'waiting' : $ticket->status));
        $ticket->update([
            'status' => $status, 'last_message_at' => now(),
            'assigned_to' => $ticket->assigned_to ?? $staff->id, 'assigned_name' => $ticket->assigned_name ?? $staff->name,
            'resolved_at' => in_array($status, ['resolved', 'closed'], true) ? now() : null,
        ]);
        if (!$internal) {
            $ticket->user?->notify(new SupportReplyNotification($ticket));
            // Demande envoyée depuis une officine du back-office : son auteur est prévenu.
            if ($ticket->staff_user_id && $ticket->shop_id) {
                \App\Services\StaffNotifier::toStaff((int) $ticket->staff_user_id, 'support', "Réponse de l’assistance · {$ticket->reference}", \Illuminate\Support\Str::limit($data['body'], 140), "/admin/officine/{$ticket->shop_id}/support?ticket={$ticket->id}");
            }
        }
        StaffAuditLog::record($internal ? 'support.note' : 'support.reply', $ticket, null, ['statut' => $status], null, "{$ticket->reference} · {$ticket->subject}");

        return response()->json(['message' => $internal ? 'Note interne ajoutée.' : 'Réponse envoyée.']);
    }

    /** Statut, priorité, attribution (à soi-même ou à un collègue). */
    public function update(Request $request, SupportTicket $ticket): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(SupportTicket::STATUSES)],
            'priority' => ['sometimes', Rule::in(SupportTicket::PRIORITIES)],
            'assigned_to' => ['sometimes', 'nullable', 'integer', Rule::exists('backoffice.staff_users', 'id')->where('active', true)],
        ]);
        $old = $ticket->only(array_keys($data));
        if (array_key_exists('assigned_to', $data)) {
            $data['assigned_name'] = $data['assigned_to'] ? \App\Models\Backoffice\StaffUser::find($data['assigned_to'])->name : null;
        }
        if (isset($data['status'])) {
            $data['resolved_at'] = in_array($data['status'], ['resolved', 'closed'], true) ? now() : null;
        }
        $ticket->update($data);
        StaffAuditLog::record('support.updated', $ticket, $old, $ticket->only(array_keys($old)), null, "{$ticket->reference} · {$ticket->subject}");

        return response()->json(['message' => 'Ticket mis à jour.', 'ticket' => $this->row($ticket->fresh('shop'))]);
    }

    /* ---------- Retours envoyés depuis le site ---------- */

    public function feedback(Request $request): JsonResponse
    {
        $v = $request->validate(['status' => ['nullable', Rule::in(Feedback::STATUSES)], 'type' => ['nullable', Rule::in(Feedback::TYPES)], 'per_page' => ['nullable', 'integer', 'min:5', 'max:100']]);

        return response()->json(Feedback::query()
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->latest()->paginate($v['per_page'] ?? 25, ['id', 'name', 'email', 'type', 'rating', 'message', 'page', 'status', 'admin_reply', 'replied_at', 'created_at']));
    }

    public function updateFeedback(Request $request, Feedback $feedback): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(Feedback::STATUSES)], 'admin_reply' => ['sometimes', 'nullable', 'string', 'max:3000']]);
        if (array_key_exists('admin_reply', $data) && $data['admin_reply']) {
            $data['replied_at'] = now();
        }
        $feedback->update($data);
        StaffAuditLog::record('support.feedback_updated', $feedback, null, collect($data)->only('status')->all(), null, 'Retour #' . $feedback->id);

        return response()->json(['message' => 'Retour mis à jour.']);
    }

    private function row(SupportTicket $t): array
    {
        return [
            ...$t->only(['id', 'reference', 'subject', 'category', 'priority', 'status', 'requester_name', 'assigned_to', 'assigned_name', 'created_at', 'last_message_at', 'resolved_at']),
            'category_label' => SupportTicket::CATEGORIES[$t->category] ?? $t->category,
            'source' => $t->staff_user_id ? 'officine' : ($t->shop_id ? 'pharmacie' : 'utilisateur'),
            'shop' => $t->shop?->only(['id', 'name']),
        ];
    }
}
