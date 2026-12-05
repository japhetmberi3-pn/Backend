<?php

namespace App\Support;

/**
 * Neutralise la syntaxe Markdown dans un texte saisi par un utilisateur
 * (nom, produit, adresse...) avant de l'insérer dans un e-mail Markdown.
 *
 * Sans cela, un nom comme « [Cliquez ici](https://site-pirate) »
 * deviendrait un vrai lien dans un e-mail envoyé par la boutique.
 *
 * À utiliser dans les vues avec {{ }} : Blade échappe ensuite le HTML
 * (< > & " ') ; ces caractères ne sont donc pas traités ici.
 */
class MarkdownText
{
    public static function escape(?string $text): string
    {
        if ($text === null) {
            return '';
        }

        // Une seule ligne : empêche les titres, listes, citations...
        $text = preg_replace('/\s+/u', ' ', $text);

        // Ponctuation ayant un sens en Markdown (préfixée par « \ »).
        return preg_replace(
            '/([\\\\`*_{}\[\]()#+\-.!|~])/',
            '\\\\$1',
            trim($text)
        );
    }
}
