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
        'image',
        // Fiche réglementaire (back-office, §7)
        'dci',
        'dosage',
        'form',
        'packaging',
        'laboratory',
        'barcode',
        'prescription_required',
    ];

    protected $casts = [
        'prescription_required' => 'boolean',
        'archived_at' => 'datetime',
    ];

    /** Produits visibles par le public : non archivés, pharmacie non suspendue. */
    public function scopePubliclyVisible($query)
    {
        return $query->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('shop_id')->orWhereHas('shop', fn ($s) => $s->where('account_status', 'active')));
    }

    /** URL publique de la photo, ajoutée au JSON. */
    protected $appends = ['image_url'];

    protected static function booted(): void
    {
        // Journal des mouvements de stock (commande, ajustement de la pharmacie…) :
        // sert au rapport « état du stock » envoyé 24 h après une baisse.
        static::updated(function (Product $product) {
            $old = (int) $product->getOriginal('stock');
            $new = (int) $product->stock;

            if ($old === $new) {
                return;
            }

            $request = app()->runningInConsole() && !app()->runningUnitTests() ? null : request();

            StockMovement::create([
                'product_id' => $product->id,
                'shop_id' => $product->shop_id,
                // Un membre du back-office n'est pas un utilisateur PharmaConnect.
                'user_id' => $request?->user() instanceof User ? $request->user()->id : null,
                'old_stock' => $old,
                'new_stock' => $new,
                'change' => $new - $old,
                'reason' => match (true) {
                    $request?->is('api/orders') ?? false => 'commande',
                    $request?->is('api/orders/*') ?? false => 'commande modifiée',
                    $request === null => 'système',
                    default => 'ajustement',
                },
            ]);
        });

        // Produit supprimé : sa photo aussi.
        static::deleted(function (Product $product) {
            if ($product->image) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($product->image);
            }
        });
    }

    protected function imageUrl(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(
            fn () => $this->image ? asset('storage/' . $this->image) : null
        );
    }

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
