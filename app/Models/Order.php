<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use \App\Models\Concerns\Auditable;

    use HasFactory;

    protected $fillable = [
        'user_id',
        'status',
        'order_type',

        // Paiement
        'payment_method',
        'payment_status',
        'paid_at',

        // Informations du destinataire
        'recipient_name',
        'phone',

        // Adresse de livraison
        'city',
        'neighborhood',
        'address',
        'address_details',

        // Position GPS
        'latitude',
        'longitude',

        // Informations complémentaires
        'delivery_note',

        // Livraison
        'delivery_date',
        'delivery_time',
    ];

    protected $casts = [
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'delivery_date' => 'date',
        'paid_at' => 'datetime',
    ];

    // Pas de relation "paymentMethod" : en JSON elle s'appellerait
    // "payment_method" et écraserait le code du mode de paiement.

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function auditLabel(): string
    {
        return 'Commande #' . $this->id;
    }
}
