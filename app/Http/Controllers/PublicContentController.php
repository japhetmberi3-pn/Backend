<?php

namespace App\Http\Controllers;

use App\Models\Content;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;

/** Contenus publiés et réglages publics, lus par le site PharmaConnect. */
class PublicContentController extends Controller
{
    /** Pages (titres), FAQ, bandeau et coordonnées du support : de quoi construire l'en-tête et le pied de page. */
    public function site(): JsonResponse
    {
        $published = Content::published()->orderBy('position')->orderBy('title');

        return response()->json([
            'pages' => (clone $published)->where('type', 'page')->get(['slug', 'title']),
            'faq' => (clone $published)->where('type', 'faq')->get(['slug', 'title', 'body']),
            'banner' => (clone $published)->where('type', 'banner')->first(['title', 'body']),
            // Carrousel de l'accueil : seulement les images publiées qui ont une photo.
            'slides' => (clone $published)->where('type', 'slide')->whereNotNull('image')->get(['title', 'body', 'image', 'link'])
                ->map(fn (Content $c) => ['title' => $c->title, 'body' => $c->body, 'image_url' => $c->image_url, 'link' => $c->link])->values(),
            'settings' => Settings::all(publicOnly: true),
            // Textes modifiés dans le back-office (module « Textes du site »).
            'texts' => (object) \App\Services\SiteTexts::overrides(),
        ]);
    }

    public function page(string $slug): JsonResponse
    {
        return response()->json(Content::published()->where('type', 'page')->where('slug', $slug)->firstOrFail(['slug', 'title', 'body', 'updated_at']));
    }
}
