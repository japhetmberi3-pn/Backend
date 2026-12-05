<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Garde-fou appelé par RefreshDatabase juste AVANT
     * de vider la base : on refuse de toucher une base
     * qui n'est pas une base de test (nom en « _test »).
     */
    protected function beforeRefreshingDatabase()
    {
        $connection = config('database.default');
        $database = (string) config(
            "database.connections.{$connection}.database"
        );

        $isTestDatabase =
            $database === ':memory:' ||
            Str::endsWith($database, '_test');

        if (!$isTestDatabase) {
            throw new RuntimeException(
                "Tests interrompus : la base « {$database} » n'est pas une base de test. " .
                'Utilise une base dont le nom finit par « _test ».'
            );
        }
    }
}
