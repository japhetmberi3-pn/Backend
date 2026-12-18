<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\AppContext;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Paramètres de la plateforme, modifiables dans le back-office (module Paramètres).
 * Règle : chaque paramètre agit réellement sur PharmaConnect (rien de décoratif).
 * « public » : transmis au site (pied de page, bandeau, inscriptions, livraison…).
 */
class Settings
{
    public const GROUPS = [
        'identity' => ['Identité et mentions légales', 'Affichées sur le site, les reçus PDF, les e-mails et les rapports.'],
        'contact' => ['Contact et support', 'Affichés sur le site (pied de page, page Assistance).'],
        'site' => ['Site et inscriptions', 'Ouverture du site et des inscriptions.'],
        'orders' => ['Commandes et réservations', 'Règles appliquées à chaque commande.'],
        'stock' => ['Stocks et pharmacies', 'Alertes de stock, péremptions et certification.'],
        'subscriptions' => ['Abonnements', 'Rappels et échéances des abonnements.'],
        'telephony' => ['Téléphonie et CRM', 'Rappels des relances, modèles de messages WhatsApp et conservation du journal des appels.'],
        'security' => ['Sécurité du back-office', 'Sessions et protection contre les tentatives de connexion.'],
    ];

    /**
     * clé => [groupe, libellé, type, défaut, règles, public, aide]
     * types : string, text, int, bool, email, phone, url, list (nombres séparés par des virgules)
     */
    public const DEFINITIONS = [
        // Identité
        'platform_name' => ['identity', 'Nom de la plateforme', 'string', 'PharmaConnect', ['string', 'min:2', 'max:80'], true, 'Affiché dans l’en-tête du site, les e-mails, reçus et rapports.'],
        'platform_tagline' => ['identity', 'Slogan', 'string', 'Trouvez votre médicament.', ['nullable', 'string', 'max:120'], true, 'Grand titre de la page d’accueil.'],
        'company_name' => ['identity', 'Raison sociale', 'string', 'MUZAYA', ['nullable', 'string', 'max:120'], true, 'Société éditrice : pied de page et reçus.'],
        'company_rccm' => ['identity', 'N° RCCM', 'string', null, ['nullable', 'string', 'max:60'], true, 'Mentions légales des reçus.'],
        'company_niu' => ['identity', 'NIU (identifiant fiscal)', 'string', null, ['nullable', 'string', 'max:60'], true, 'Mentions légales des reçus.'],
        'company_address' => ['identity', 'Adresse du siège', 'string', null, ['nullable', 'string', 'max:200'], true, 'Pied de page et reçus.'],
        // Contact
        'support_email' => ['contact', 'E-mail du support', 'email', null, ['nullable', 'email', 'max:150'], true, null],
        'support_phone' => ['contact', 'Téléphone du support', 'phone', null, ['nullable', 'string', 'max:30', 'regex:/^[0-9 +().-]*$/'], true, null],
        'support_whatsapp' => ['contact', 'WhatsApp du support', 'phone', null, ['nullable', 'string', 'max:30', 'regex:/^[0-9 +().-]*$/'], true, 'Bouton « WhatsApp » de la page Assistance.'],
        'support_hours' => ['contact', 'Horaires du support', 'string', null, ['nullable', 'string', 'max:120'], true, 'Ex. « Lun–Sam, 8h–18h ».'],
        'social_facebook' => ['contact', 'Page Facebook', 'url', null, ['nullable', 'url:https', 'max:200'], true, 'Lien du pied de page.'],
        'social_instagram' => ['contact', 'Compte Instagram', 'url', null, ['nullable', 'url:https', 'max:200'], true, 'Lien du pied de page.'],
        // Site
        'maintenance_mode' => ['site', 'Mode maintenance', 'bool', false, ['boolean'], true, 'Le site affiche une page de maintenance ; commandes et inscriptions sont suspendues.'],
        'maintenance_message' => ['site', 'Message d’information', 'text', null, ['nullable', 'string', 'max:300'], true, 'Bandeau en haut du site (et texte de la page de maintenance).'],
        'client_registration_open' => ['site', 'Inscription des clients ouverte', 'bool', true, ['boolean'], true, 'Fermée : plus de nouveau compte client (formulaire et Google).'],
        // Commandes
        'reservation_hours' => ['orders', 'Expiration des réservations (heures)', 'int', 48, ['integer', 'min:1', 'max:720'], false, 'Une réservation non confirmée est annulée et son stock libéré après ce délai.'],
        'delivery_enabled' => ['orders', 'Livraison à domicile proposée', 'bool', true, ['boolean'], true, 'Désactivée : seul le retrait en pharmacie est possible.'],
        'delivery_fee' => ['orders', 'Frais de livraison (FCFA)', 'int', 1000, ['integer', 'min:0', 'max:100000'], true, 'Ancien tarif unique. Sur PharmaConnect, les prix se règlent dans Livraisons → Services de livraison.'],
        'min_order_amount' => ['orders', 'Montant minimum d’une commande (FCFA)', 'int', 0, ['integer', 'min:0', 'max:10000000'], true, '0 : pas de minimum.'],
        'sms_enabled' => ['orders', 'SMS aux clients', 'bool', true, ['boolean'], false, 'Commande disponible, en route (avec le code de remise), annulée, paiement confirmé. Nécessite un fournisseur de SMS (SMS_DRIVER).'],
        'prescription_days' => ['orders', 'Conservation des ordonnances (jours)', 'int', 30, ['integer', 'min:1', 'max:365'], false, 'Après la remise ou l’annulation de la commande, la photo de l’ordonnance est effacée passé ce délai.'],
        'max_quantity_per_item' => ['orders', 'Quantité maximale par produit', 'int', 20, ['integer', 'min:1', 'max:1000'], true, 'Limite les réservations abusives d’un même médicament.'],
        'order_emails_enabled' => ['orders', 'E-mails de commande', 'bool', true, ['boolean'], false, 'Confirmation envoyée au client et à la pharmacie à chaque commande.'],
        // Stocks
        'low_stock_threshold' => ['stock', 'Seuil de stock faible', 'int', 5, ['integer', 'min:1', 'max:1000'], true, 'Un produit à ce niveau ou moins est signalé « stock faible ».'],
        'expiry_alert_days' => ['stock', 'Alerte de péremption (jours)', 'int', 90, ['integer', 'min:7', 'max:730'], false, 'Un lot qui périme dans ce délai est signalé.'],
        'stock_report_delay_hours' => ['stock', 'Délai du rapport de stock (heures)', 'int', 24, ['integer', 'min:1', 'max:168'], false, 'Notification envoyée à la pharmacie après une baisse de stock.'],
        'certification_min_products' => ['stock', 'Produits en vente pour la certification', 'int', null, ['integer', 'min:1', 'max:10000'], false, 'Modifier ce nombre recalcule aussitôt toutes les pharmacies.'],
        // Abonnements
        'subscription_reminder_days' => ['subscriptions', 'Rappels avant échéance (jours)', 'list', '15,7,1', ['string', 'max:40', 'regex:/^\s*\d{1,3}(\s*,\s*\d{1,3}){0,5}\s*$/'], false, 'Jours avant l’échéance où le pharmacien est prévenu, séparés par des virgules.'],
        'subscription_alert_days' => ['subscriptions', 'Échéance « proche » (jours)', 'int', 15, ['integer', 'min:1', 'max:90'], false, 'Pour le tableau de bord et le filtre « échéance proche ».'],
        // Sécurité
        // Téléphonie et CRM
        'crm_reminder_minutes' => ['telephony', 'Rappel d’une relance (minutes avant)', 'int', 30, ['integer', 'min:0', 'max:1440'], false, 'Notification envoyée au commercial avant l’heure prévue.'],
        'crm_partner_inactive_days' => ['telephony', 'Partenaire inactif après (jours)', 'int', 14, ['integer', 'min:3', 'max:90'], false, 'Sans commande, vente, mouvement de stock ni connexion pendant ce délai, le commercial est alerté et une relance est programmée.'],
        'crm_whatsapp_presentation' => ['telephony', 'Message WhatsApp : présentation', 'text', "Bonjour {contact}, je suis {commercial} de PharmaConnect. Nous aidons les pharmacies de {ville} à recevoir des commandes en ligne et à suivre leur stock. Puis-je vous présenter la plateforme en quelques minutes ?", ['nullable', 'string', 'max:1000'], false, 'Modèle proposé sur la fiche. {pharmacie}, {contact}, {ville} et {commercial} sont remplacés automatiquement.'],
        'crm_whatsapp_relance' => ['telephony', 'Message WhatsApp : relance', 'text', "Bonjour {contact}, c’est {commercial} de PharmaConnect. Je reviens vers vous au sujet de notre dernier échange. Avez-vous un moment cette semaine ?", ['nullable', 'string', 'max:1000'], false, 'Mêmes remplacements automatiques.'],
        'crm_whatsapp_bienvenue' => ['telephony', 'Message WhatsApp : bienvenue', 'text', "Bienvenue sur PharmaConnect, {pharmacie} ! Je reste votre contact pour toute question. {commercial}", ['nullable', 'string', 'max:1000'], false, 'Pour une pharmacie qui vient de s’inscrire.'],
        'call_log_months' => ['telephony', 'Conservation du journal des appels (mois)', 'int', 24, ['integer', 'min:1', 'max:120'], false, 'Les appels plus anciens sont supprimés. Les comptes rendus restent dans les fiches commerciales.'],
        'backoffice_session_minutes' => ['security', 'Durée d’une session (minutes)', 'int', null, ['integer', 'min:15', 'max:1440'], false, 'Après ce délai, il faut se reconnecter au back-office.'],
        'backoffice_max_login_attempts' => ['security', 'Tentatives de connexion avant blocage', 'int', null, ['integer', 'min:3', 'max:20'], false, null],
        'backoffice_two_factor_required' => ['security', 'Double authentification obligatoire pour l’équipe PharmaConnect', 'bool', false, ['boolean'], false, 'Activée : chaque membre de l’équipe (rôle plateforme) doit configurer une application d’authentification avant d’utiliser le back-office.'],
        'backoffice_lockout_minutes' => ['security', 'Durée du blocage (minutes)', 'int', 15, ['integer', 'min:1', 'max:1440'], false, 'Après trop de tentatives échouées.'],
    ];

    /** Valeur par défaut, y compris celles qui viennent de la configuration (.env). */
    public static function defaultFor(string $key): mixed
    {
        return match ($key) {
            'certification_min_products' => (int) config('pharma.certification_min_products', 50),
            'backoffice_session_minutes' => (int) config('backoffice.session_minutes', 480),
            'backoffice_max_login_attempts' => (int) config('backoffice.max_login_attempts', 5),
            default => self::DEFINITIONS[$key][3] ?? null,
        };
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $fallback = $default ?? self::defaultFor($key);
        if (!AppContext::isPharma()) {
            return $fallback;
        }
        try {
            $value = Cache::remember("settings:{$key}", 60, fn () => Setting::find($key)?->value);
        } catch (Throwable) {
            return $fallback; // table absente (avant migration) : valeur par défaut
        }
        if ($value === null || $value === '') {
            return $fallback;
        }

        return match (self::DEFINITIONS[$key][2] ?? 'string') {
            'int' => (int) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => $value,
        };
    }

    public static function bool(string $key): bool
    {
        return (bool) self::get($key);
    }

    /** Liste d'entiers (ex. « 15,7,1 »). */
    public static function ints(string $key): array
    {
        return collect(explode(',', (string) self::get($key)))->map(fn ($v) => (int) trim($v))->filter(fn ($v) => $v > 0)->unique()->sortDesc()->values()->all();
    }

    public static function all(bool $publicOnly = false): array
    {
        $out = [];
        foreach (self::DEFINITIONS as $key => $def) {
            if (!$publicOnly || $def[5]) {
                $out[$key] = self::get($key);
            }
        }

        return $out;
    }

    public static function put(array $values, ?string $by = null): void
    {
        foreach ($values as $key => $value) {
            if (!isset(self::DEFINITIONS[$key])) {
                continue;
            }
            $stored = is_bool($value) ? ($value ? '1' : '0') : ($value === null ? null : (string) $value);
            Setting::updateOrCreate(['key' => $key], ['value' => $stored, 'updated_by' => $by]);
            Cache::forget("settings:{$key}");
        }
    }
}
