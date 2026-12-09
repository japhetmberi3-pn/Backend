<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Ticket d'assistance : demande d'une pharmacie ou d'un utilisateur, traitée par l'équipe MUZAYA. */
class SupportTicket extends Model
{
    public const CATEGORIES = ['technique' => 'Problème technique', 'commande' => 'Commande / réservation', 'compte' => 'Compte et accès', 'abonnement' => 'Abonnement', 'catalogue' => 'Catalogue et stocks', 'autre' => 'Autre'];
    public const PRIORITIES = ['basse', 'normale', 'haute', 'urgente'];
    public const STATUSES = ['open', 'in_progress', 'waiting', 'resolved', 'closed'];

    protected $fillable = ['reference', 'shop_id', 'user_id', 'staff_user_id', 'requester_name', 'requester_email', 'subject', 'category', 'priority', 'status', 'assigned_to', 'assigned_name', 'last_message_at', 'resolved_at'];

    protected $casts = ['last_message_at' => 'datetime', 'resolved_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (SupportTicket $t) {
            do {
                $t->reference = 'SUP-' . now()->format('ym') . '-' . strtoupper(substr(str_shuffle('ABCDEFGHJKMNPQRSTUVWXYZ23456789'), 0, 5));
            } while (static::where('reference', $t->reference)->exists());
        });
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'ticket_id')->orderBy('id');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Fil visible du demandeur (sans les notes internes de l'équipe). */
    public function publicThread(): array
    {
        return $this->messages->where('internal', false)->values()->map(fn ($m) => $m->only(['id', 'author_type', 'author_name', 'body', 'created_at']))->all();
    }
}
