<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;

/**
 * Ajoute le modèle au journal d'audit : chaque création, modification et suppression
 * est enregistrée avec son auteur, sa date et les valeurs avant / après.
 *
 * Un modèle peut définir :
 * - auditExclude(): array  champs à ne jamais copier (contenu privé, champs techniques) ;
 * - auditLabel(): string   nom lisible de l'élément (« Commande #12 »).
 *
 * Note : les mises à jour en masse (Model::where()->update()) ne passent pas
 * par les événements Eloquent et ne sont donc pas auditées.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($model) => AuditLog::recordFor($model, AuditLog::CREATED));
        static::updated(fn ($model) => AuditLog::recordFor($model, AuditLog::UPDATED));
        static::deleted(fn ($model) => AuditLog::recordFor($model, AuditLog::DELETED));
    }
}
