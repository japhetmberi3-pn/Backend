<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use App\Models\Conversation;
use App\Models\User;

#[Fillable([
    'conversation_id',
    'sender_id',
    'message',
    'attachment_path',
    'attachment_name',
    'attachment_mime',
    'attachment_size',
    'read_at',
])]
class Message extends Model
{
    /** Types acceptés en pièce jointe (contrôlés sur le contenu du fichier, pas sur son nom). */
    public const ATTACHMENT_MIMES = 'jpg,jpeg,png,webp,gif,pdf,doc,docx,xls,xlsx,txt';

    /** Taille maximale d'une pièce jointe, en kilo-octets (10 Mo). */
    public const ATTACHMENT_MAX_KB = 10240;

    /** Types affichés directement dans la discussion (jamais de SVG : il peut contenir du code). */
    public const INLINE_IMAGES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    protected $hidden = ['attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size'];

    protected $appends = ['attachment'];

    /** Pièce jointe telle que vue par le site : jamais le chemin du fichier sur le serveur. */
    public function getAttachmentAttribute(): ?array
    {
        if (! $this->attachment_path) {
            return null;
        }

        return [
            'name' => $this->attachment_name,
            'mime' => $this->attachment_mime,
            'size' => (int) $this->attachment_size,
            'is_image' => in_array($this->attachment_mime, self::INLINE_IMAGES, true),
            'url' => '/messages/' . $this->id . '/attachment',
        ];
    }

    protected static function booted(): void
    {
        // Le fichier disparaît avec son message.
        static::deleted(function (Message $m) {
            if ($m->attachment_path) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($m->attachment_path);
            }
        });
    }

    use \App\Models\Concerns\Auditable;

    // Le message appartient à une conversation
    public function conversation()
    {
        return $this->belongsTo(
            Conversation::class,
            'conversation_id'
        );
    }

    // Le message appartient à l'utilisateur qui l'a envoyé
    public function sender()
    {
        return $this->belongsTo(
            User::class,
            'sender_id'
        );
    }

    /** Le contenu des messages est privé : seuls l'envoi et la suppression sont audités. */
    public function auditExclude(): array
    {
        return ['message', 'read_at'];
    }

    public function auditLabel(): string
    {
        return 'Message #' . $this->id . ' (conversation #' . $this->conversation_id . ')';
    }
}
