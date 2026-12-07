<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Entrée du journal d'audit. Ajout seul : une fois écrite, elle ne peut être
 * ni modifiée ni supprimée par l'application.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const DELETED = 'deleted';

    /** Jamais copiés dans l'audit, quel que soit le modèle. */
    private const NEVER = [
        'password', 'remember_token', 'google_id', 'tracking_token',
        'last_seen_at', 'created_at', 'updated_at',
    ];

    protected $fillable = [
        'user_id', 'actor_name', 'actor_email', 'actor_role',
        'event', 'auditable_type', 'auditable_id', 'auditable_label',
        'old_values', 'new_values', 'ip', 'user_agent', 'url',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException("Le journal d'audit ne peut pas être modifié."));
        static::deleting(fn () => throw new LogicException("Le journal d'audit ne peut pas être supprimé."));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Enregistre un changement de $model. Ne lève jamais d'exception :
     * l'audit ne doit pas faire échouer l'opération auditée.
     */
    public static function recordFor(Model $model, string $event): void
    {
        try {
            $hidden = array_merge(self::NEVER, $model->getHidden(), method_exists($model, 'auditExclude') ? $model->auditExclude() : []);
            $keep = fn (array $values) => self::clean(array_diff_key($values, array_flip($hidden)));

            [$old, $new] = match ($event) {
                self::CREATED => [null, $keep($model->getAttributes())],
                self::UPDATED => [
                    $keep(array_intersect_key($model->getOriginal(), $model->getChanges())),
                    $keep($model->getChanges()),
                ],
                default => [$keep($model->getOriginal()), null],
            };

            // Mise à jour de champs techniques uniquement (ex. last_seen_at) : rien à auditer.
            if ($event === self::UPDATED && !$new) {
                return;
            }

            $request = app()->runningInConsole() && !app()->runningUnitTests() ? null : request();
            $actor = self::actor($model, $event);
            // Action faite depuis le back-office : l'auteur est un membre de l'équipe MUZAYA.
            $staff = $request?->user() instanceof \App\Models\Backoffice\StaffUser ? $request->user()->loadMissing('role') : null;

            (new static())->setConnection($model->getConnectionName())->fill([
                'user_id' => $staff ? null : $actor?->getKey(),
                'actor_name' => $staff ? $staff->name . ' (back-office)' : ($actor?->name ?? (app()->runningInConsole() && !app()->runningUnitTests() ? 'Console' : null)),
                'actor_email' => $staff?->email ?? $actor?->email,
                // Colonne de 20 caractères : « bo: » + slug du rôle.
                'actor_role' => $staff ? Str::limit('bo:' . $staff->role?->slug, 20, '') : $actor?->role,
                'event' => $event,
                'auditable_type' => class_basename($model),
                'auditable_id' => $model->getKey(),
                'auditable_label' => Str::limit(self::label($model), 250),
                'old_values' => $old ?: null,
                'new_values' => $new ?: null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250) : null,
                'url' => $request ? Str::limit($request->method() . ' /' . ltrim($request->path(), '/'), 250) : null,
            ])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Auteur : l'utilisateur connecté ; à défaut, le compte lui-même s'il vient d'être créé (inscription). */
    private static function actor(Model $model, string $event): ?User
    {
        try {
            // Routes publiques (ex. POST /feedback) : le token est lu par le garde sanctum.
            $user = request()->user() ?? request()->user('sanctum');
        } catch (Throwable) {
            $user = null;
        }

        if (!$user && $model instanceof User && $event === self::CREATED) {
            return $model;
        }

        return $user instanceof User ? $user : null;
    }

    private static function label(Model $model): string
    {
        if (method_exists($model, 'auditLabel')) {
            return $model->auditLabel();
        }

        return trim(($model->getAttribute('name') ?? class_basename($model)) . ' #' . $model->getKey());
    }

    /** Valeurs lisibles et de taille raisonnable. */
    private static function clean(array $values): array
    {
        return array_map(function ($v) {
            if ($v instanceof \DateTimeInterface) {
                return $v->format('Y-m-d H:i:s');
            }
            if (is_string($v)) {
                return Str::limit($v, 500);
            }

            return is_scalar($v) || $v === null ? $v : json_encode($v);
        }, $values);
    }
}
