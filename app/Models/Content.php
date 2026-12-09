<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Contenu du site géré depuis le back-office : page, question de FAQ ou bandeau d'annonce. */
class Content extends Model
{
    public const TYPES = ['page' => 'Page', 'faq' => 'Question de FAQ', 'banner' => 'Bandeau d’annonce'];

    protected $fillable = ['type', 'slug', 'title', 'body', 'position', 'published', 'published_at', 'updated_by'];

    protected $casts = ['published' => 'boolean', 'published_at' => 'datetime', 'position' => 'integer'];

    public function scopePublished($q)
    {
        return $q->where('published', true);
    }
}
