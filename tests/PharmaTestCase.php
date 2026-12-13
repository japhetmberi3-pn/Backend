<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

/**
 * Pour les tests qui touchent la base de PharmaConnect (connexion « pharma »).
 *
 * - La base de test pharma (pharmaconnect_test) est recréée une fois par exécution,
 *   avant l'ouverture des transactions.
 * - Chaque test tourne dans une transaction sur les DEUX bases, annulée à la fin.
 */
abstract class PharmaTestCase extends TestCase
{
    use RefreshDatabase;

    private static bool $pharmaMigrated = false;

    protected $connectionsToTransact = ['mysql', 'pharma', 'backoffice'];

    protected function beforeRefreshingDatabase()
    {
        if (!self::$pharmaMigrated) {
            Artisan::call('migrate:fresh', ['--database' => 'pharma', '--force' => true]);
            Artisan::call('migrate:fresh', ['--database' => 'backoffice', '--path' => 'database/migrations/backoffice', '--force' => true]);
            self::$pharmaMigrated = true;
        }
    }

    /** En-têtes d'une requête envoyée par le back-office. */
    protected function backofficeHeaders(?string $token = null): array
    {
        return array_filter([
            'X-App' => 'pharmaconnect-admin',
            'Accept' => 'application/json',
            'Authorization' => $token ? "Bearer {$token}" : null,
        ]);
    }

    private ?string $memberToken = null;

    /**
     * En-têtes du site PharmaConnect avec un compte client connecté : le catalogue,
     * les pharmacies et l'itinéraire sont réservés aux comptes connectés.
     */
    protected function memberHeaders(): array
    {
        if ($this->memberToken === null) {
            $previous = \App\Support\AppContext::current();
            \App\Support\AppContext::use(\App\Support\AppContext::PHARMA);
            $member = \App\Models\User::create(['name' => 'Membre', 'email' => 'membre' . uniqid() . '@test.cg', 'password' => 'motdepasse1', 'role' => 'client']);
            $this->memberToken = $member->createToken('membre')->plainTextToken;
            \App\Support\AppContext::use($previous);
        }

        return $this->pharmaHeaders($this->memberToken);
    }

    /** En-têtes d'une requête envoyée par le front PharmaConnect. */
    protected function pharmaHeaders(?string $token = null): array
    {
        return array_filter([
            'X-App' => 'pharmaconnect',
            'Authorization' => $token ? "Bearer {$token}" : null,
        ]);
    }
}
