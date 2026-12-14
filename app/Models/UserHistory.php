<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une ligne de l'historique personnel d'un utilisateur. */
class UserHistory extends Model
{
    /** Au-delà, l'entrée est supprimée (comme l'auto-suppression de Google). */
    public const RETENTION_DAYS = 30;

    public const TYPES = ['search', 'product', 'pharmacy', 'order'];

    protected $table = 'user_history';

    protected $fillable = ['user_id', 'type', 'ref_id', 'label', 'detail', 'url'];

    protected $casts = ['ref_id' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Entrées encore conservées (moins de 30 jours). */
    public function scopeRetained($query)
    {
        return $query->where('updated_at', '>=', now()->subDays(self::RETENTION_DAYS));
    }

    /**
     * Ajoute (ou remonte en tête) une entrée. Le même élément consulté plusieurs fois
     * le même jour n'apparaît qu'une fois, à l'heure de la dernière visite.
     */
    public static function record(User $user, string $type, ?int $refId, string $label, string $url, ?string $detail = null): ?self
    {
        $label = mb_substr(trim(preg_replace('/\s+/u', ' ', $label)), 0, 160);
        if ($label === '') {
            return null;
        }

        $same = static::where('user_id', $user->id)->where('type', $type)
            ->where('created_at', '>=', now()->startOfDay())
            ->when($refId !== null, fn ($q) => $q->where('ref_id', $refId), fn ($q) => $q->where('label', $label))
            ->first();

        if ($same) {
            $same->fill(['label' => $label, 'detail' => $detail ? mb_substr($detail, 0, 160) : null, 'url' => $url])->touch();

            return $same;
        }

        return static::create([
            'user_id' => $user->id, 'type' => $type, 'ref_id' => $refId,
            'label' => $label, 'detail' => $detail ? mb_substr($detail, 0, 160) : null, 'url' => $url,
        ]);
    }
}
