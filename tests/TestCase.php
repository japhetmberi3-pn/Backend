<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Garde-fou exécuté AVANT que RefreshDatabase ne vide la base : on refuse de toucher
     * une base qui n'est pas une base de test (nom en « _test »), ni pour ShopX ni pour
     * PharmaConnect.
     *
     * Placé dans setUpTraits() et non dans beforeRefreshingDatabase() : le trait
     * RefreshDatabase définit lui-même beforeRefreshingDatabase(), qui écrasait
     * silencieusement l'ancien garde-fou (il ne s'exécutait jamais).
     */
    protected function setUpTraits()
    {
        if (isset(class_uses_recursive(static::class)[RefreshDatabase::class])) {
            $this->assertTestDatabase((string) config('database.connections.' . config('database.default') . '.database'));
            $this->assertTestDatabase((string) config('database.connections.pharma.database'));
            $this->assertTestDatabase((string) config('database.connections.backoffice.database'));
        }

        return parent::setUpTraits();
    }

    private function assertTestDatabase(string $database): void
    {
        if ($database !== ':memory:' && !Str::endsWith($database, '_test')) {
            throw new RuntimeException(
                "Tests interrompus : la base « {$database} » n'est pas une base de test. " .
                'Utilise une base dont le nom finit par « _test ».'
            );
        }
    }
}
