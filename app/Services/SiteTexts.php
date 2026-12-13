<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\AppContext;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Textes du site PharmaConnect modifiables dans le back-office (module « Textes du site »).
 * Seuls les textes modifiés sont stockés (table settings, clés « text.* ») ; sinon le texte d'origine s'affiche.
 * Les textes d'origine sont aussi dans pharma-connect/src/lib/texts.ts (affichage immédiat) : garder les deux identiques.
 */
class SiteTexts
{
    public const PREFIX = 'text.';

    /** groupe => [titre, description] */
    public const GROUPS = [
        'home' => ['Page d’accueil', 'Sous le grand titre (le titre lui-même est le slogan des Paramètres).'],
        'guest' => ['Écran de connexion', 'Panneau de présentation affiché aux visiteurs non connectés.'],
        'login' => ['Connexion', 'Formulaire de connexion.'],
        'register' => ['Création de compte', 'Formulaire de création d’un compte client.'],
        'assistance' => ['Assistance', 'En-tête de la page d’aide.'],
        'menu' => ['Menu des clients', 'Noms des rubriques du menu.'],
        'footer' => ['Pied de page', 'Présentation en bas de chaque page.'],
    ];

    /** clé => [groupe, libellé, texte d'origine, longueur maximale] */
    public const DEFINITIONS = [
        'home.badge' => ['home', 'Bandeau au-dessus du titre', 'Brazzaville · Pointe-Noire · partout au Congo', 80],
        'home.subtitle' => ['home', 'Texte sous le titre', 'Trouvez quelle pharmacie l’a en stock, comparez les prix et réservez-le en ligne. Plus besoin de faire le tour des officines.', 300],
        'home.trust1_title' => ['home', 'Atout 1 : titre', 'Pharmacies vérifiées', 60],
        'home.trust1_text' => ['home', 'Atout 1 : texte', 'Chaque officine est contrôlée par PharmaConnect avant d’apparaître.', 160],
        'home.trust2_title' => ['home', 'Atout 2 : titre', 'Prix et stocks à jour', 60],
        'home.trust2_text' => ['home', 'Atout 2 : texte', 'Mis à jour par les pharmacies elles-mêmes, à chaque vente.', 160],
        'home.trust3_title' => ['home', 'Atout 3 : titre', 'Jusqu’à la porte', 60],
        'home.trust3_text' => ['home', 'Atout 3 : texte', 'Distance, horaires d’ouverture et itinéraire pas à pas.', 160],
        'home.how_title' => ['home', '« Comment ça marche » : titre', 'Comment ça marche', 60],
        'home.step1_title' => ['home', 'Étape 1 : titre', 'Cherchez', 40],
        'home.step1_text' => ['home', 'Étape 1 : texte', 'Tapez le nom du médicament ou de la substance active, ou parcourez les catégories.', 200],
        'home.step2_title' => ['home', 'Étape 2 : titre', 'Comparez', 40],
        'home.step2_text' => ['home', 'Étape 2 : texte', 'Voyez les pharmacies qui l’ont en stock, leurs prix, leurs horaires et leur position.', 200],
        'home.step3_title' => ['home', 'Étape 3 : titre', 'Réservez', 40],
        'home.step3_text' => ['home', 'Étape 3 : texte', 'Réservez en ligne : la pharmacie prépare votre commande, vous la retirez au comptoir.', 200],
        'guest.point1' => ['guest', 'Point fort 1', 'Comparez le prix et la disponibilité de vos médicaments', 120],
        'guest.point2' => ['guest', 'Point fort 2', 'Trouvez la pharmacie la plus proche, avec l’itinéraire', 120],
        'guest.point3' => ['guest', 'Point fort 3', 'Pharmacies vérifiées et référencées par l’équipe PharmaConnect', 120],
        'guest.note' => ['guest', 'Mention en bas du panneau', 'Espace réservé aux membres : connectez-vous pour continuer.', 120],
        'login.title' => ['login', 'Titre', 'Connexion', 60],
        'login.signup_prompt' => ['login', 'Question avant le bouton', 'Pas encore de compte ?', 80],
        'login.signup_button' => ['login', 'Bouton de création de compte', 'Créer un compte', 40],
        'login.pharmacist_hint' => ['login', 'Mention pour les pharmaciens', 'Pharmacien : connectez-vous avec les identifiants remis par l’équipe PharmaConnect.', 200],
        'register.title' => ['register', 'Titre', 'Créer un compte', 60],
        'register.subtitle' => ['register', 'Sous-titre', 'Gratuit, pour comparer les prix et réserver vos médicaments.', 160],
        'register.pharmacist_title' => ['register', 'Encadré pharmacien : titre', 'Vous êtes pharmacien ?', 60],
        'register.pharmacist_text' => ['register', 'Encadré pharmacien : texte', 'Les pharmacies sont vérifiées et référencées par l’équipe PharmaConnect, qui vous remet vos identifiants.', 300],
        'assistance.title' => ['assistance', 'Titre', 'Comment pouvons-nous vous aider ?', 80],
        'assistance.subtitle' => ['assistance', 'Sous-titre', 'Une commande, votre compte, votre pharmacie ou un paiement : notre équipe vous répond.', 200],
        'menu.cart' => ['menu', 'Panier', 'Mon panier', 30],
        'menu.orders' => ['menu', 'Commandes', 'Mes commandes', 30],
        'footer.about' => ['footer', 'Présentation', 'Trouvez votre médicament, comparez les prix des pharmacies partenaires et réservez en ligne, partout au Congo-Brazzaville.', 300],
        'footer.badge' => ['footer', 'Badge', 'Pharmacies vérifiées par PharmaConnect', 80],
    ];

    /** Textes modifiés seulement (clé => texte), pour le site. */
    public static function overrides(): array
    {
        if (!AppContext::isPharma()) {
            return [];
        }
        try {
            return Cache::remember('site_texts', 60, fn () => Setting::where('key', 'like', self::PREFIX . '%')
                ->whereNotNull('value')->where('value', '!=', '')
                ->pluck('value', 'key')
                ->mapWithKeys(fn ($v, $k) => [substr($k, strlen(self::PREFIX)) => $v])
                ->only(array_keys(self::DEFINITIONS))
                ->all());
        } catch (Throwable) {
            return []; // table absente : textes d'origine
        }
    }

    public static function get(string $key): string
    {
        return self::overrides()[$key] ?? (self::DEFINITIONS[$key][2] ?? '');
    }

    /** Enregistre les textes ; une valeur vide rétablit le texte d'origine. */
    public static function put(array $values, ?string $by = null): void
    {
        foreach ($values as $key => $value) {
            if (!isset(self::DEFINITIONS[$key])) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '' || $value === self::DEFINITIONS[$key][2]) {
                Setting::where('key', self::PREFIX . $key)->delete();
            } else {
                Setting::updateOrCreate(['key' => self::PREFIX . $key], ['value' => $value, 'updated_by' => $by]);
            }
        }
        Cache::forget('site_texts');
    }
}
