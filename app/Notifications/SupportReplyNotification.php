<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** Le support MUZAYA a répondu à une demande d'assistance. */
class SupportReplyNotification extends Notification
{
    use Queueable;

    public function __construct(public SupportTicket $ticket)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'support',
            'message' => "Le support PharmaConnect a répondu à votre demande {$this->ticket->reference} « {$this->ticket->subject} ».",
            'ticket_id' => $this->ticket->id,
            'url' => '/assistance?ticket=' . $this->ticket->id,
        ];
    }
}
