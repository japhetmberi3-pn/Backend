<?php

namespace Tests\Unit;

use App\Models\Shop;
use Tests\TestCase;

/** Distance pharmacie ↔ visiteur (« Autour de moi »), formule de haversine. */
class ShopDistanceTest extends TestCase
{
    private function shop(?float $lat, ?float $lng): Shop
    {
        return (new Shop())->forceFill(['latitude' => $lat, 'longitude' => $lng]);
    }

    public function test_une_pharmacie_non_placee_n_a_pas_de_distance(): void
    {
        $this->assertNull($this->shop(null, null)->distanceTo(-4.26, 15.24));
        $this->assertNull($this->shop(-4.26, null)->distanceTo(-4.26, 15.24));
    }

    public function test_meme_point_distance_nulle(): void
    {
        $this->assertSame(0.0, $this->shop(-4.2634, 15.2429)->distanceTo(-4.2634, 15.2429));
    }

    public function test_distances_reelles_au_congo(): void
    {
        // Brazzaville → Pointe-Noire : ≈ 380 km à vol d'oiseau.
        $this->assertEqualsWithDelta(380, $this->shop(-4.7761, 11.8635)->distanceTo(-4.2634, 15.2429), 10);
        // Deux quartiers de Brazzaville : quelques km.
        $this->assertEqualsWithDelta(4.5, $this->shop(-4.2690, 15.2830)->distanceTo(-4.2634, 15.2429), 0.5);
    }

    public function test_la_distance_est_symetrique_et_arrondie_au_metre_pres(): void
    {
        $a = $this->shop(-4.2690, 15.2830)->distanceTo(-4.2634, 15.2429);
        $b = $this->shop(-4.2634, 15.2429)->distanceTo(-4.2690, 15.2830);
        $this->assertSame($a, $b);
        $this->assertSame(round($a, 2), $a);
    }

    public function test_les_coordonnees_sont_des_nombres(): void
    {
        $shop = (new Shop())->forceFill(['latitude' => '-4.2634000', 'longitude' => '15.2429000']);
        $this->assertSame(-4.2634, $shop->latitude);
        $this->assertIsFloat($shop->longitude);
    }

    public function test_seules_les_pharmacies_actives_et_non_refusees_sont_publiques(): void
    {
        $wheres = collect(Shop::query()->publiclyVisible()->getQuery()->wheres)->map(fn ($w) => [$w['column'], $w['operator'], $w['value']])->all();
        $this->assertSame([['account_status', '=', 'active'], ['verification_status', '!=', 'rejected']], $wheres);
    }

    public function test_les_champs_internes_sont_caches_en_json(): void
    {
        $json = (new Shop())->forceFill(['name' => 'X', 'verification_note' => 'n', 'verified_by' => 'v', 'suspension_reason' => 's'])->toArray();
        $this->assertSame(['name' => 'X'], $json);
    }
}
