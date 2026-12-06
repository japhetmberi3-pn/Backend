<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Feedback extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $table = 'feedback';

    public const TYPES = ['suggestion', 'bug', 'plainte', 'compliment', 'autre'];
    public const STATUSES = ['new', 'in_progress', 'resolved'];

    protected $fillable = [
        'user_id', 'name', 'email', 'type', 'rating', 'message', 'page',
        'status', 'admin_reply', 'replied_at',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'replied_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditLabel(): string
    {
        return 'Retour #' . $this->id . ' (' . $this->type . ')';
    }
}
