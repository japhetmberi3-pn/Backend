<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class ActivityLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    public const INFO = 'info';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    /** Durée de conservation (php artisan model:prune). */
    public const KEEP_DAYS = 90;

    protected $fillable = [
        'user_id', 'level', 'category', 'action', 'description',
        'method', 'path', 'status', 'ip', 'user_agent', 'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /**
     * Enregistre une entrée. Ne lève jamais d'exception :
     * le journal ne doit pas faire échouer l'action journalisée.
     */
    public static function record(
        string $action,
        string $description,
        array $attributes = [],
        ?Request $request = null,
    ): ?self {
        try {
            $request ??= request();

            return static::create([
                'level' => self::INFO,
                'category' => Str::before($action, '.'),
                'action' => $action,
                'description' => Str::limit($description, 250),
                'user_id' => $request?->user() instanceof User ? $request->user()->id : null,
                'method' => $request?->method(),
                'path' => $request ? Str::limit('/' . ltrim($request->path(), '/'), 250) : null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250) : null,
                ...$attributes,
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
