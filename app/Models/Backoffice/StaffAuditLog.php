<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * Journal des actions du back-office (§18) : qui, quoi, quand, sur quelle donnée,
 * anciennes / nouvelles valeurs et motif. Ajout seulement : ni modification ni suppression.
 */
class StaffAuditLog extends Model
{
    protected $connection = 'backoffice';

    public const UPDATED_AT = null;

    protected $fillable = ['staff_user_id', 'shop_id', 'actor_name', 'actor_role', 'action', 'target_type', 'target_id', 'target_label', 'old_values', 'new_values', 'reason', 'ip', 'user_agent'];

    protected $casts = ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le journal du back-office ne peut pas être modifié.'));
        static::deleting(fn () => throw new LogicException('Le journal du back-office ne peut pas être supprimé.'));
    }

    public static function record(string $action, ?Model $target = null, ?array $old = null, ?array $new = null, ?string $reason = null, ?string $label = null): self
    {
        $request = request();
        $actor = $request->user();
        $actor = $actor instanceof StaffUser ? $actor->loadMissing('role') : null;

        return static::create([
            'staff_user_id' => $actor?->id,
            // Action faite dans l'espace d'une officine : journal de l'activité des employés.
            'shop_id' => $request->attributes->get('officine_shop_id'),
            'actor_name' => $actor?->name,
            'actor_role' => $request->attributes->get('officine_role') ?? $actor?->role?->slug,
            'action' => $action,
            'target_type' => $target ? class_basename($target) : null,
            'target_id' => $target?->getKey(),
            'target_label' => Str::limit($label ?? ($target && method_exists($target, 'auditLabel') ? $target->auditLabel() : ($target?->name ?? null)) ?? '', 250) ?: null,
            'old_values' => $old,
            'new_values' => $new,
            'reason' => $reason,
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250),
        ]);
    }
}
