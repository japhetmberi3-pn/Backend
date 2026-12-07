<?php

namespace Tests\Feature;

use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Filtre des produits (GET /products/browse, public).
 */
class ProductFilterTest extends PharmaTestCase
{
    use CreatesShopData;

    private array $shops = [];

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);

        $a = $this->seller();
        $b = $this->seller();
        $this->shops = [$a->shop->id, $b->shop->id];

        $this->productOf($a, ['name' => 'Doliprane 1000', 'description' => "Catégorie : Douleur et fièvre\nParacétamol", 'price' => 1500, 'stock' => 20]);
        $this->productOf($a, ['name' => 'Efferalgan', 'description' => 'paracétamol effervescent', 'price' => 2000, 'stock' => 3]);
        $this->productOf($b, ['name' => 'Amoxicilline 500', 'description' => 'Catégorie : Antibiotiques', 'price' => 4200, 'stock' => 0]);
        $this->productOf($b, ['name' => 'Vitamine C 100%', 'description' => 'Catégorie : Vitamines', 'price' => 900, 'stock' => 50, 'image' => 'pharmaconnect/product-images/x.jpg']);
    }

    private function names(array $query): array
    {
        return collect($this->getJson('/api/products/browse?' . http_build_query($query), $this->pharmaHeaders())->assertOk()->json('data'))
            ->pluck('name')->all();
    }

    public function test_sans_filtre_tous_les_produits_avec_les_facettes(): void
    {
        $res = $this->getJson('/api/products/browse?sort=name', $this->pharmaHeaders())->assertOk();

        $this->assertSame(['Amoxicilline 500', 'Doliprane 1000', 'Efferalgan', 'Vitamine C 100%'], collect($res->json('data'))->pluck('name')->all());
        $this->assertSame(4, $res->json('total'));
        $this->assertCount(2, $res->json('facets.shops'));
        $this->assertEquals(900, $res->json('facets.min_price'));
        $this->assertEquals(4200, $res->json('facets.max_price'));
    }

    public function test_texte_categorie_et_mots_cles(): void
    {
        $this->assertSame(['Doliprane 1000', 'Efferalgan'], $this->names(['q' => 'paracétamol', 'sort' => 'name']));
        $this->assertSame(['Doliprane 1000'], $this->names(['category' => 'Douleur et fièvre']));
        // Les mots-clés retrouvent les produits pas encore classés.
        $this->assertSame(['Doliprane 1000', 'Efferalgan'], $this->names(['category' => 'Douleur et fièvre', 'kw' => ['paracétamol'], 'sort' => 'name']));
    }

    public function test_pharmacie_prix_disponibilite_et_photo(): void
    {
        $this->assertSame(['Amoxicilline 500', 'Vitamine C 100%'], $this->names(['shop_id' => $this->shops[1], 'sort' => 'name']));
        $this->assertSame(['Doliprane 1000', 'Efferalgan'], $this->names(['min_price' => 1000, 'max_price' => 2000, 'sort' => 'price_asc']));
        $this->assertSame(['Vitamine C 100%', 'Doliprane 1000', 'Efferalgan'], $this->names(['availability' => 'in_stock', 'sort' => 'price_asc']));
        $this->assertSame(['Efferalgan'], $this->names(['availability' => 'low']));
        $this->assertSame(['Amoxicilline 500'], $this->names(['availability' => 'out']));
        $this->assertSame(['Vitamine C 100%'], $this->names(['with_image' => 1]));
        $this->assertSame(['Amoxicilline 500', 'Efferalgan', 'Doliprane 1000', 'Vitamine C 100%'], $this->names(['sort' => 'price_desc']));
    }

    public function test_les_jokers_sql_sont_cherches_tels_quels(): void
    {
        $this->assertSame(['Vitamine C 100%'], $this->names(['q' => '100%']));
        $this->assertSame(['Vitamine C 100%'], $this->names(['q' => '%']));
        $this->assertSame([], $this->names(['q' => '_']));
    }

    public function test_pagination_et_parametres_invalides(): void
    {
        $res = $this->getJson('/api/products/browse?per_page=3&page=2&sort=name', $this->pharmaHeaders())->assertOk();
        $this->assertSame(['Vitamine C 100%'], collect($res->json('data'))->pluck('name')->all());
        $this->assertSame(2, $res->json('last_page'));

        $this->getJson('/api/products/browse?sort=hack', $this->pharmaHeaders())->assertUnprocessable();
        $this->getJson('/api/products/browse?per_page=1000', $this->pharmaHeaders())->assertUnprocessable();
    }
}
