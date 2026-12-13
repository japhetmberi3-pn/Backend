<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Quel site sert la requête en cours : ShopX (par défaut), PharmaConnect ou son back-office.
 * Même code, mais PharmaConnect a sa propre base, son Gmail, son front et son app Reverb.
 */
class AppContext
{
    public const SHOPX = 'shopx';
    public const PHARMA = 'pharmaconnect';
    /** Back-office MUZAYA : administre les données de PharmaConnect, ses comptes vivent dans la base « backoffice ». */
    public const BACKOFFICE = 'pharmaconnect-admin';

    /** Préfixe du paramètre OAuth "state" : le retour de Google n'a ni en-tête ni token. */
    private const STATE_PREFIX = 'pharmaconnect:';

    /** Clés de config modifiées pour PharmaConnect. */
    private const KEYS = [
        'database.default',
        'app.name',
        'mail.from.name',
        'services.frontend.url',
        'services.google.gmail_return_path',
        'services.google.gmail_token_file',
        'broadcasting.connections.reverb.key',
        'broadcasting.connections.reverb.secret',
        'broadcasting.connections.reverb.app_id',
    ];

    /**
     * Valeurs ShopX d'origine, gardées pour revenir en arrière : dans un processus qui sert
     * plusieurs requêtes (tests, Octane, files d'attente), une requête ShopX qui suit une
     * requête PharmaConnect ne doit jamais rester sur la base de PharmaConnect.
     */
    private const SHOPX_SNAPSHOT = 'app.context.shopx';

    public static function current(): string
    {
        return app()->bound('app.context') ? app('app.context') : self::SHOPX;
    }

    /** Dossier de fichiers envoyés, séparé par application (ex. pharmaconnect/product-images). */
    public static function storageDir(string $dir): string
    {
        return self::isPharma() ? 'pharmaconnect/' . $dir : $dir;
    }

    /** Données de PharmaConnect (le site PharmaConnect ou son back-office). */
    /** « pharmacie » sur PharmaConnect, « boutique » sur ShopX (messages partagés par les deux sites). */
    public static function shopNoun(): string
    {
        return self::isPharma() ? 'pharmacie' : 'boutique';
    }

    public static function isPharma(): bool
    {
        return in_array(self::current(), [self::PHARMA, self::BACKOFFICE], true);
    }

    public static function isBackoffice(): bool
    {
        return self::current() === self::BACKOFFICE;
    }

    public static function detect(Request $request): string
    {
        $value = $request->header('X-App') ?? $request->query('app');

        if ($value === null && str_starts_with((string) $request->query('state'), self::STATE_PREFIX)) {
            $value = self::PHARMA;
        }

        return match ($value) {
            self::PHARMA => self::PHARMA,
            self::BACKOFFICE => self::BACKOFFICE,
            default => self::SHOPX,
        };
    }

    /**
     * Applique la configuration du site. À appeler avant tout accès à la base.
     */
    public static function use(string $app): void
    {
        // Instantané pris une fois par application (pas en statique : chaque test a la sienne).
        if (!app()->bound(self::SHOPX_SNAPSHOT)) {
            app()->instance(self::SHOPX_SNAPSHOT, collect(self::KEYS)->mapWithKeys(fn ($k) => [$k => config($k)])->all());
        }
        $shopx = app(self::SHOPX_SNAPSHOT);

        app()->instance('app.context', $app);

        // Jetons Sanctum : ceux du back-office vivent dans sa propre base.
        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(
            $app === self::BACKOFFICE ? \App\Models\Backoffice\BackofficeToken::class : \Laravel\Sanctum\PersonalAccessToken::class
        );

        if ($app === self::SHOPX) {
            config($shopx);
            DB::setDefaultConnection($shopx['database.default']);

            return;
        }

        $pharma = config('pharma');

        // Connexion "pharma" (config/database.php) = même MySQL, base pharmaconnect.
        config([
            'database.default' => 'pharma',
            'app.name' => $pharma['name'],
            'mail.from.name' => $pharma['name'],
            'services.frontend.url' => $pharma['frontend_url'],
            'services.google.gmail_return_path' => $pharma['gmail_return_path'],
            'services.google.gmail_token_file' => $pharma['gmail_token_file'],
        ]);

        if (!empty($pharma['reverb']['key'])) {
            config([
                'broadcasting.connections.reverb.key' => $pharma['reverb']['key'],
                'broadcasting.connections.reverb.secret' => $pharma['reverb']['secret'],
                'broadcasting.connections.reverb.app_id' => $pharma['reverb']['app_id'],
            ]);
        }

        DB::setDefaultConnection('pharma');

        if ($app === self::BACKOFFICE) {
            config([
                'app.name' => config('backoffice.name'),
                'services.frontend.url' => config('backoffice.frontend_url'),
            ]);
        }
    }

    /** "state" OAuth à envoyer à Google pour revenir dans le bon site. */
    public static function state(string $state): string
    {
        return self::isPharma() ? self::STATE_PREFIX . $state : $state;
    }

    /** Retire le préfixe du site d'un "state" OAuth reçu. */
    public static function stripState(mixed $state): string
    {
        $state = is_string($state) ? $state : '';

        return str_starts_with($state, self::STATE_PREFIX) ? substr($state, strlen(self::STATE_PREFIX)) : $state;
    }
}
