<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Message $message
    ) {
    }

    /**
     * Canaux de diffusion :
     *
     * - le canal de la conversation (fil de discussion ouvert) ;
     * - le canal privé de chaque destinataire, pour mettre à jour
     *   ses compteurs même s'il n'a pas la conversation ouverte.
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel(
                'conversation.' . $this->message->conversation_id
            ),
        ];

        $recipientIds = $this->message
            ->conversation
            ->participants()
            ->where('users.id', '!=', $this->message->sender_id)
            ->pluck('users.id');

        foreach ($recipientIds as $recipientId) {
            $channels[] = new PrivateChannel(
                'App.Models.User.' . $recipientId
            );
        }

        return $channels;
    }

    /**
     * Nom de l'événement envoyé au frontend.
     */
    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    /**
     * Données envoyées au frontend.
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'conversation_id' => $this->message->conversation_id,
            'sender_id' => $this->message->sender_id,
            'message' => $this->message->message,
            'attachment' => $this->message->attachment,
            'read_at' => $this->message->read_at,
            'created_at' => $this->message->created_at,
        ];
    }
}