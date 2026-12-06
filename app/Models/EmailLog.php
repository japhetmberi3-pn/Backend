<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\AppContext;
use Illuminate\Support\Str;

/**
 * Suivi d'un e-mail de commande (envoi + ouverture).
 */
class EmailLog extends Model
{
    public const SENT = 'sent';
    public const PENDING = 'pending';
    public const FAILED = 'failed';

    protected $fillable = [
        'order_id',
        'user_id',
        'email',
        'audience',
        'status',
        'attempts',
        'last_error',
        'sent_at',
        'tracking_token',
        'opened_at',
        'last_opened_at',
        'open_count',
    ];

    // Le jeton du pixel ne doit jamais sortir dans l'API.
    protected $hidden = [
        'tracking_token',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'opened_at' => 'datetime',
            'last_opened_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (EmailLog $log) {
            $log->tracking_token ??= Str::random(48);
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * URL publique du pixel de suivi.
     */
    public function trackingUrl(): string
    {
        // ?app=… : le pixel est chargé sans en-tête, il doit dire dans quelle base chercher.
        return route('emails.open', array_filter([
            'token' => $this->tracking_token,
            'app' => AppContext::isPharma() ? AppContext::PHARMA : null,
        ]));
    }
}
