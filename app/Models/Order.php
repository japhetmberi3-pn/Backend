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
        'assigned_at' => 'datetime',
        'out_for_delivery_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cash_remitted_at' => 'datetime',
    ];

    // Pas de relation "paymentMethod" : en JSON elle s'appellerait
    // "payment_method" et écraserait le code du mode de paiement.

    /** Caractères du n° de suivi : sans 0/O ni 1/I/L, pour être dicté ou recopié sans erreur. */
    /** PharmaConnect : une commande terminée ou annulée reste visible 30 jours dans l'historique du client. */
    public const CLIENT_HISTORY_DAYS = 30;

    /** Étapes d'une livraison à domicile. */
    public const DELIVERY_STATUSES = ['to_assign', 'assigned', 'on_the_way', 'delivered', 'failed'];

    /** Le code de remise n'est montré qu'au client (il le donne au livreur). */
    protected $hidden = ['delivery_code'];

    public function courier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public const FINISHED_STATUSES = ['delivered', 'cancelled', 'completed'];

    /**
     * Commandes que le client voit encore : en cours, ou terminées depuis moins de 30 jours.
     * Les données restent en base (comptabilité et stock de la pharmacie) : elles sortent seulement de sa vue.
     */
    public function scopeVisibleToClient($query)
    {
        if (!\App\Support\AppContext::isPharma()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNotIn('status', self::FINISHED_STATUSES)
            ->orWhere('updated_at', '>=', now()->subDays(self::CLIENT_HISTORY_DAYS)));
    }

    public function visibleToClient(): bool
    {
        return !\App\Support\AppContext::isPharma()
            || !in_array($this->status, self::FINISHED_STATUSES, true)
            || $this->updated_at === null
            || $this->updated_at->gte(now()->subDays(self::CLIENT_HISTORY_DAYS));
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    /** Commande à payer en ligne dont le paiement n'est pas (encore) reçu. */
    public function awaitingPayment(): bool
    {
        return $this->payment_method === 'mobile_money' && $this->payment_status !== 'paid';
    }

    private const TRACKING_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->tracking_number ??= self::newTrackingNumber($order->getConnection()->getName());
            // Livraison à domicile : à organiser, avec un code de remise et les frais du moment.
            if ($order->order_type === 'delivery' && $order->delivery_status === null && \Illuminate\Support\Facades\Schema::connection($order->getConnection()->getName())->hasColumn('orders', 'delivery_status')) {
                $order->delivery_status = 'to_assign';
                $order->delivery_code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
                // Frais : ceux du service de livraison choisi, sinon le tarif des Paramètres.
                $order->delivery_fee ??= (int) rescue(fn () => \App\Services\Settings::get('delivery_fee', 0), 0, false);
            }
        });

        // Mobile Money : tant que le paiement n'est pas reçu, la commande ne peut être que refusée ou annulée,
        // quel que soit l'écran (site, officine, back-office).
        static::updating(function (Order $order) {
            if ($order->isDirty('status') && in_array($order->status, ['confirmed', 'preparing', 'shipped', 'delivered'], true) && $order->awaitingPayment()) {
                abort(422, 'Paiement Mobile Money pas encore reçu : la commande ne peut pas être confirmée.');
            }
        });

        // Le client est prévenu à chaque changement de statut (cloche + notification sur l'appareil),
        // quel que soit l'écran qui le change (site, back-office, expiration automatique).
        static::updated(function (Order $order) {
            $actor = auth()->user();
            $self = $actor instanceof \App\Models\User && $actor->id === $order->user_id; // le client a agi lui-même
            if (!$self && $order->wasChanged('status') && isset(\App\Notifications\OrderStatusNotification::MESSAGES[$order->status])) {
                rescue(fn () => $order->user?->notify(new \App\Notifications\OrderStatusNotification($order)), report: true);
            }
            // SMS (PharmaConnect) : après la réponse pour un écran, tout de suite pour une tâche planifiée.
            if ($order->wasChanged('status')) {
                $copy = clone $order;
                $send = fn () => rescue(fn () => \App\Services\Sms\Sms::orderChanged($copy), report: true);
                app()->runningInConsole() ? $send() : dispatch($send)->afterResponse();
            }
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

    public function prescription(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(OrderPrescription::class);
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
