<?php

namespace Tests\Unit;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Numéro de suivi : PC-AAMM-XXXXXX (PharmaConnect) ou SX-… (ShopX), sans caractères ambigus. */
class TrackingNumberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Aucun numéro n'existe encore : on simule la base sans s'y connecter.
        DB::shouldReceive('connection->table->where->exists')->andReturn(false);
    }

    public function test_format_pharmaconnect_et_shopx(): void
    {
        $this->assertMatchesRegularExpression('/^PC-2612-[A-Z0-9]{6}$/', Order::newTrackingNumber('pharma', '2026-12-07'));
        $this->assertMatchesRegularExpression('/^SX-2601-[A-Z0-9]{6}$/', Order::newTrackingNumber('mysql', '2026-01-15'));
    }

    public function test_pas_de_caracteres_ambigus(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $code = substr(Order::newTrackingNumber('pharma', '2026-12-07'), -6);
            $this->assertDoesNotMatchRegularExpression('/[01IOL]/', $code, "Code ambigu : {$code}");
        }
    }

    public function test_les_numeros_varient(): void
    {
        $numbers = array_map(fn () => Order::newTrackingNumber('pharma', '2026-12-07'), range(1, 50));
        $this->assertGreaterThan(45, count(array_unique($numbers)));
    }
}
