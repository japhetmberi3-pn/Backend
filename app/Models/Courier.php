<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Transporteur (livreur indépendant ou société de livraison) : de PharmaConnect (shop_id null) ou d'une pharmacie. */
class Courier extends Model
{
    public const VEHICLES = ['moto' => 'Moto', 'voiture' => 'Voiture', 'velo' => 'Vélo', 'pied' => 'À pied', 'tricycle' => 'Tricycle'];

    public const KINDS = ['person' => 'Livreur indépendant', 'company' => 'Société de livraison'];

    protected $fillable = ['shop_id', 'kind', 'name', 'contact_name', 'phone', 'vehicle', 'plate_number', 'id_number', 'zone', 'fee_per_delivery', 'notes', 'active'];

    protected $casts = ['active' => 'boolean', 'fee_per_delivery' => 'integer', 'session_expires_at' => 'datetime', 'access_created_at' => 'datetime', 'last_seen_at' => 'datetime'];

    /** Jamais renvoyés au navigateur. */
    protected $hidden = ['access_hash', 'pin_hash', 'session_hash', 'pin_failures', 'session_expires_at'];

    /** Nombre d'erreurs de PIN avant blocage de l'accès (il faut alors un nouveau lien). */
    public const MAX_PIN_FAILURES = 5;
}
