<?php

namespace App\Notifications;

use App\Models\Broadcast;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Annonce MUZAYA : dans l'application, et par e-mail si demandé. */
class BroadcastNotification extends Notification
{
    use Queueable;

    public function __construct(public Broadcast $broadcast, public bool $withEmail = false)
    {
    }

    public function via(object $notifiable): array
    {
        return $this->withEmail && $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['type' => 'announcement', 'title' => $this->broadcast->title, 'message' => $this->broadcast->title . ' — ' . $this->broadcast->message, 'broadcast_id' => $this->broadcast->id];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())->subject($this->broadcast->title)->greeting('Bonjour ' . $notifiable->name . ',')->line($this->broadcast->message)->salutation('L’équipe ' . \App\Services\Settings::get('platform_name'));
    }
}
