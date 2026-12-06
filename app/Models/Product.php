<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use \App\Models\Concerns\Auditable;

    /**
     * Champs du vendeur visibles publiquement.
     */
    public const PUBLIC_USER = 'user:id,name,email,role,profile_photo';

    use HasFactory;

    protected $fillable = [
        'user_id',
        'shop_id',
        'name',
        'description',
        'price',
        'stock',
    ];

    /*
     * Un produit appartient à un utilisateur.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /*
     * Un produit appartient à une boutique.
     */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /*
     * Un produit peut être présent dans plusieurs articles de commande.
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function auditLabel(): string
    {
        return $this->name . ' (#' . $this->id . ')';
    }
}
