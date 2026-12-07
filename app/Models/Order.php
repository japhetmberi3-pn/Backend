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

    /** Caractères du n° de suivi : sans 0/O ni 1/I/L, pour être dicté ou recopié sans erreur. */
    private const TRACKING_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->tracking_number ??= self::newTrackingNumber($order->getConnection()->getName());
        });
    }

    /**
     * N° de suivi unique : préfixe de l'application, année-mois, 6 caractères aléatoires.
     * Ex. PC-2612-K7M4XQ (PharmaConnect), SX-2612-… (ShopX). Non devinable à partir de l'id.
     */
    public static function newTrackingNumber(?string $connection = null, $date = null): string
    {
        $connection ??= config('database.default');
        $prefix = $connection === 'pharma' ? 'PC' : 'SX';
        $month = \Illuminate\Support\Carbon::parse($date ?? now())->format('ym');

        do {
            $random = '';
            for ($i = 0; $i < 6; $i++) {
                $random .= self::TRACKING_ALPHABET[random_int(0, strlen(self::TRACKING_ALPHABET) - 1)];
            }
            $number = "{$prefix}-{$month}-{$random}";
        } while (\Illuminate\Support\Facades\DB::connection($connection)->table('orders')->where('tracking_number', $number)->exists());

        return $number;
    }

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
