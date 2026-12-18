<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Échange ou événement sur une fiche commerciale (appel, visite, note, changement d'étape…). */
class CrmActivity extends Model
{
    protected $connection = 'backoffice';

    /** Types saisis par le commercial. « etape », « attribution » et « creation » sont ajoutés par le système. */
    public const TYPES = ['appel' => 'Appel', 'visite' => 'Visite', 'rendez_vous' => 'Rendez-vous', 'presentation' => 'Présentation', 'whatsapp' => 'WhatsApp', 'message' => 'E-mail ou SMS', 'note' => 'Note'];

    /** Résultat d'une prise de contact. */
    public const OUTCOMES = ['joint' => 'Contact abouti', 'interesse' => 'Intéressé', 'a_rappeler' => 'À rappeler', 'pas_interesse' => 'Pas intéressé', 'sans_reponse' => 'Sans réponse'];

    protected $guarded = ['id'];

    protected $casts = ['occurred_at' => 'datetime', 'meta' => 'array'];

    public function call(): BelongsTo
    {
        return $this->belongsTo(RingoverCall::class, 'call_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CrmAccount::class, 'crm_account_id');
    }
}
