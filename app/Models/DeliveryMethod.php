<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Service de livraison proposé au client à la commande (nom, logo, délai, prix). */
class DeliveryMethod extends Model
{
    public const KINDS = ['standard' => 'Standard', 'express' => 'Express', 'scheduled' => 'Sur rendez-vous', 'night' => 'De nuit'];

    protected $fillable = ['name', 'description', 'price', 'delay_label', 'kind', 'courier_id', 'logo_path', 'active', 'position'];

    protected $casts = ['price' => 'integer', 'active' => 'boolean', 'position' => 'integer', 'courier_id' => 'integer'];

    protected $appends = ['logo_url'];

    protected $hidden = ['logo_path'];

    public function courier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? asset('storage/' . $this->logo_path) : null;
    }

    /** Ce que voit le client : sans données internes. */
    public function publicRow(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'description' => $this->description, 'price' => $this->price,
            'delay_label' => $this->delay_label, 'kind' => $this->kind, 'logo_url' => $this->logo_url,
            // Le client voit le nom d'une société partenaire, jamais le nom d'un livreur indépendant.
            'partner' => $this->courier?->kind === 'company' && $this->courier->active ? $this->courier->name : null,
        ];
    }
}
