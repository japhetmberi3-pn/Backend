<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Contenu du site géré depuis le back-office : page, question de FAQ ou bandeau d'annonce. */
class Content extends Model
{
    public const TYPES = ['page' => 'Page', 'faq' => 'Question de FAQ', 'banner' => 'Bandeau d’annonce', 'slide' => 'Image de l’accueil'];

    /** Lien d'une image de l'accueil : page du site (« /produits?… ») ou adresse https ; jamais « // », « javascript: »… */
    public const LINK_PATTERN = '~^(/(?![/\\\\])[^\\s]*|https://[^\\s/\\\\]+[^\\s]*)$~i';

    protected $fillable = ['type', 'slug', 'title', 'body', 'image', 'link', 'position', 'published', 'published_at', 'updated_by'];

    protected $appends = ['image_url'];

    protected $casts = ['published' => 'boolean', 'published_at' => 'datetime', 'position' => 'integer'];

    /** Adresse publique de l'image (carrousel de l'accueil). */
    public function getImageUrlAttribute(): ?string
    {
        return $this->image ? asset('storage/' . $this->image) : null;
    }

    public function scopePublished($q)
    {
        return $q->where('published', true);
    }
}
