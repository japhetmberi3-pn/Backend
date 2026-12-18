<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Code promo : pourcentage ou montant fixe sur les articles d'une commande (hors livraison).
 * Une utilisation = une commande non annulée : annuler la commande rend l'utilisation.
 */
class PromoCode extends Model
{
    protected $fillable = ['code', 'label', 'type', 'value', 'min_amount', 'max_discount', 'max_uses', 'per_user', 'shop_id', 'first_order_only', 'starts_at', 'ends_at', 'active', 'created_by_name'];

    protected $casts = [
        'value' => 'integer', 'min_amount' => 'integer', 'max_discount' => 'integer', 'max_uses' => 'integer', 'per_user' => 'integer',
        'first_order_only' => 'boolean', 'active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
    ];

    public static function normalize(?string $code): string
    {
        return Str::upper(preg_replace('/\s+/', '', (string) $code));
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function uses(): int
    {
        return $this->orders()->where('status', '!=', 'cancelled')->count();
    }

    public function discountFor(float $subtotal): float
    {
        $d = $this->type === 'percent' ? $subtotal * min($this->value, 100) / 100 : (float) $this->value;
        if ($this->max_discount) {
            $d = min($d, $this->max_discount);
        }

        return round(min($d, $subtotal), 0);
    }

    /**
     * Vérifie le code pour ce client et ce panier ; renvoie le code et la remise, sinon une erreur de validation sur « promo_code ».
     * $exceptOrder : la commande en cours de création (déjà enregistrée), exclue du décompte.
     * $lock : verrouille la ligne (création de commande) pour ne pas dépasser le nombre d'utilisations.
     *
     * @return array{0: self, 1: float}
     */
    public static function check(?string $raw, User $user, float $subtotal, ?int $shopId, bool $lock = false, ?int $exceptOrder = null): array
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['promo_code' => $m]);
        $q = self::where('code', self::normalize($raw));
        $promo = ($lock ? $q->lockForUpdate() : $q)->first();
        if (!$promo || !$promo->active || ($promo->ends_at && $promo->ends_at->isPast())) {
            $fail('Ce code promo n’existe pas ou n’est plus valable.');
        }
        if ($promo->starts_at && $promo->starts_at->isFuture()) {
            $fail('Ce code promo sera valable à partir du ' . $promo->starts_at->timezone(config('pharma.timezone', 'Africa/Brazzaville'))->format('d/m/Y') . '.');
        }
        if ($promo->shop_id && $promo->shop_id !== $shopId) {
            $fail('Ce code est valable uniquement chez ' . ($promo->shop?->name ?? 'une autre pharmacie') . '.');
        }
        if ($subtotal < $promo->min_amount) {
            $fail('Ce code demande au moins ' . number_format($promo->min_amount, 0, ',', ' ') . ' FCFA d’articles.');
        }
        if ($promo->max_uses && $promo->uses() >= $promo->max_uses) {
            $fail('Ce code promo a déjà été utilisé le nombre de fois prévu.');
        }
        $mine = Order::where('user_id', $user->id)->where('status', '!=', 'cancelled')->when($exceptOrder, fn ($q, $id) => $q->whereKeyNot($id));
        if ($promo->per_user && (clone $mine)->where('promo_code_id', $promo->id)->count() >= $promo->per_user) {
            $fail('Vous avez déjà utilisé ce code promo.');
        }
        if ($promo->first_order_only && (clone $mine)->exists()) {
            $fail('Ce code est réservé à une première commande.');
        }

        return [$promo, $promo->discountFor($subtotal)];
    }
}
