<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Annonce envoyée par MUZAYA (notification dans l'application, e-mail en option). */
class Broadcast extends Model
{
    public const AUDIENCES = [
        'pharmacies' => 'Toutes les pharmacies',
        'certified' => 'Pharmacies certifiées',
        'subscribed' => 'Pharmacies abonnées',
        'clients' => 'Tous les clients',
        'everyone' => 'Tous les utilisateurs',
        'pharmacy' => 'Une pharmacie précise',
    ];

    protected $fillable = ['title', 'message', 'audience', 'shop_id', 'email', 'recipients', 'emails_sent', 'sent_by'];

    protected $casts = ['email' => 'boolean'];
}
