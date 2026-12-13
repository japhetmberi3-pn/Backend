<?php

namespace Tests\Feature;

use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Pages publiques (référencement) : pharmacies visibles sans connexion,
 * pharmacies suspendues ou refusées masquées, champs internes jamais exposés.
 */
class PharmaPublicPagesTest extends PharmaTestCase
{
    use CreatesShopData;

    public function test_pharmaconnect_est_reserve_aux_comptes_connectes(): void
    {
        AppContext::use(AppContext::PHARMA);
        $product = $this->productOf($this->seller(), ['name' => 'Doliprane']);

        // Visiteur non connecté : rien du catalogue, des pharmacies ni de l'itinéraire.
        foreach (['/api/shops', "/api/shops/{$product->shop_id}", "/api/products/{$product->id}", "/api/products/{$product->id}/offers",
            '/api/products/browse', '/api/products/search?q=Doli', '/api/seo/sitemap', '/api/route?from_lat=-4.26&from_lng=15.24&to_lat=-4.27&to_lng=15.28'] as $url) {
            $this->getJson($url, $this->pharmaHeaders())->assertUnauthorized()
                ->assertJsonPath('message', 'Connectez-vous pour accéder à PharmaConnect.');
        }
        // Un jeton invalide ne passe pas non plus.
        $this->getJson('/api/shops', $this->pharmaHeaders('1|faux'))->assertUnauthorized();
        // La page de connexion lit toujours les réglages du site.
        $this->getJson('/api/site', $this->pharmaHeaders())->assertOk();

        $this->getJson('/api/shops', $this->memberHeaders())->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.products.0.name', 'Doliprane')
            ->assertJsonMissingPath('0.suspension_reason');
        $this->getJson("/api/shops/{$product->shop_id}", $this->memberHeaders())->assertOk()
            ->assertJsonPath('products.0.name', 'Doliprane')
            ->assertJsonMissingPath('verification_note');
    }

    public function test_une_pharmacie_suspendue_ou_refusee_disparait_du_site(): void
    {
        AppContext::use(AppContext::PHARMA);
        $suspended = $this->seller()->shop;
        $suspended->forceFill(['account_status' => 'suspended', 'suspension_reason' => 'Contrôle'])->save();
        $rejected = $this->seller()->shop;
        $rejected->forceFill(['verification_status' => 'rejected'])->save();
        $visible = $this->seller()->shop;

        $this->getJson('/api/shops', $this->memberHeaders())->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $visible->id);
        $this->getJson("/api/shops/{$suspended->id}", $this->memberHeaders())->assertNotFound();
        $this->getJson("/api/shops/{$rejected->id}", $this->memberHeaders())->assertNotFound();
    }

    public function test_les_produits_archives_ne_sont_pas_listes_dans_la_pharmacie(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $this->productOf($seller, ['name' => 'Visible']);
        $this->productOf($seller, ['name' => 'Archivé'])->forceFill(['archived_at' => now()])->save();

        $this->getJson("/api/shops/{$seller->shop->id}", $this->memberHeaders())->assertOk()
            ->assertJsonCount(1, 'products')->assertJsonPath('products.0.name', 'Visible');
    }

    public function test_la_fiche_produit_n_expose_pas_les_champs_internes_de_la_pharmacie(): void
    {
        AppContext::use(AppContext::PHARMA);
        $product = $this->productOf($this->seller());
        $product->shop->forceFill(['verification_note' => 'note interne', 'verified_by' => 'Équipe'])->save();

        $this->getJson("/api/products/{$product->id}", $this->memberHeaders())->assertOk()
            ->assertJsonMissingPath('shop.verification_note')->assertJsonMissingPath('shop.verified_by');
    }

    public function test_le_sitemap_liste_seulement_les_pages_publiques(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $this->productOf($seller, ['name' => 'Coartem']);
        $hidden = $this->seller();
        $this->productOf($hidden, ['name' => 'Caché']);
        $hidden->shop->forceFill(['account_status' => 'suspended'])->save();

        $res = $this->getJson('/api/seo/sitemap', $this->memberHeaders())->assertOk();
        $this->assertSame(['Coartem'], collect($res->json('products'))->pluck('name')->all());
        $this->assertSame([$seller->shop->id], collect($res->json('pharmacies'))->pluck('id')->all());
    }

    public function test_le_pharmacien_place_sa_pharmacie_sur_la_carte(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $headers = $this->pharmaHeaders();

        $this->actingAs($seller, 'sanctum')->patchJson('/api/shop/location', ['latitude' => 48.85, 'longitude' => 2.35], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
        $this->actingAs($seller, 'sanctum')->patchJson('/api/shop/location', ['latitude' => -4.2634, 'longitude' => 15.2429], $headers)
            ->assertOk()->assertJsonPath('shop.latitude', -4.2634);

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/shops/{$seller->shop->id}", $this->memberHeaders())->assertJsonPath('longitude', 15.2429);

        $this->actingAs($seller, 'sanctum')->patchJson('/api/shop/location', ['latitude' => null, 'longitude' => null], $headers)->assertOk();
        $this->assertNull($seller->shop->fresh()->latitude);
    }

    public function test_un_client_n_a_pas_de_pharmacie_a_placer(): void
    {
        AppContext::use(AppContext::PHARMA);
        $this->actingAs($this->client(), 'sanctum')
            ->patchJson('/api/shop/location', ['latitude' => -4.26, 'longitude' => 15.24], $this->pharmaHeaders())->assertNotFound();
    }

    public function test_autour_de_moi_trie_les_pharmacies_par_distance(): void
    {
        AppContext::use(AppContext::PHARMA);
        $far = $this->seller()->shop;   // Pointe-Noire
        $far->forceFill(['latitude' => -4.7761, 'longitude' => 11.8635])->save();
        $unplaced = $this->seller()->shop;
        $near = $this->seller()->shop;  // centre de Brazzaville
        $near->forceFill(['latitude' => -4.2690, 'longitude' => 15.2830])->save();

        $res = $this->getJson('/api/shops?lat=-4.2634&lng=15.2429', $this->memberHeaders())->assertOk();

        $this->assertSame([$near->id, $far->id, $unplaced->id], collect($res->json())->pluck('id')->all());
        $this->assertEqualsWithDelta(4.5, $res->json('0.distance_km'), 0.5);
        $this->assertEqualsWithDelta(380, $res->json('1.distance_km'), 15);
        $this->assertNull($res->json('2.distance_km'));
        $this->getJson('/api/shops?lat=-4.26', $this->memberHeaders())->assertUnprocessable();
    }

    public function test_la_recherche_d_adresse_passe_par_openstreetmap_et_reste_au_congo(): void
    {
        AppContext::use(AppContext::PHARMA);
        \Illuminate\Support\Facades\Http::fake(['nominatim.openstreetmap.org/*' => \Illuminate\Support\Facades\Http::response([
            ['display_name' => 'Rue Malonga, Bacongo, Brazzaville, Congo', 'lat' => '-4.2860', 'lon' => '15.2610'],
        ])]);

        $this->actingAs($this->seller(), 'sanctum')
            ->getJson('/api/geocode?q=' . urlencode('rue Malonga Bacongo'), $this->pharmaHeaders())->assertOk()
            ->assertJsonPath('0.latitude', -4.286)->assertJsonPath('0.label', 'Rue Malonga, Bacongo, Brazzaville, Congo');

        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), 'countrycodes=cg') && str_starts_with($r->header('User-Agent')[0], 'PharmaConnect/'));
    }

    public function test_la_recherche_d_adresse_signale_une_panne_sans_la_garder_en_cache(): void
    {
        AppContext::use(AppContext::PHARMA);
        \Illuminate\Support\Facades\Http::fake(['nominatim.openstreetmap.org/*' => \Illuminate\Support\Facades\Http::response('', 500)]);
        $seller = $this->seller();

        $this->actingAs($seller, 'sanctum')->getJson('/api/geocode?q=Poto-Poto', $this->pharmaHeaders())->assertStatus(503);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has('geocode:' . md5('poto-poto')));
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/geocode?q=Poto-Poto', $this->pharmaHeaders())->assertUnauthorized();
    }

    public function test_itineraire_vers_une_pharmacie_avec_etapes(): void
    {
        AppContext::use(AppContext::PHARMA);
        \Illuminate\Support\Facades\Http::fake(['routing.openstreetmap.de/*' => \Illuminate\Support\Facades\Http::response(['code' => 'Ok', 'routes' => [[
            'distance' => 5759.4, 'duration' => 4607.8,
            'geometry' => ['coordinates' => [[15.2429, -4.2634], [15.283, -4.269]]],
            'legs' => [['steps' => [
                ['maneuver' => ['type' => 'depart', 'location' => [15.2429, -4.2634]], 'name' => '', 'distance' => 120],
                ['maneuver' => ['type' => 'turn', 'modifier' => 'left', 'location' => [15.25, -4.264]], 'name' => 'Avenue des Trois Martyrs', 'distance' => 369],
                ['maneuver' => ['type' => 'arrive', 'location' => [15.283, -4.269]], 'name' => '', 'distance' => 0],
            ]]],
        ]]])]);

        $res = $this->getJson('/api/route?from_lat=-4.2634&from_lng=15.2429&to_lat=-4.269&to_lng=15.283&mode=foot', $this->memberHeaders())->assertOk()
            ->assertJsonPath('distance', 5759)->assertJsonPath('mode', 'foot')
            ->assertJsonPath('path.0', [-4.2634, 15.2429])
            ->assertJsonPath('steps.1.modifier', 'left')->assertJsonPath('steps.1.name', 'Avenue des Trois Martyrs');
        $this->assertCount(3, $res->json('steps'));
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), 'routed-foot/route/v1/foot/15.2429,-4.2634;15.2830,-4.2690'));
    }

    public function test_itineraire_indisponible_ou_introuvable(): void
    {
        AppContext::use(AppContext::PHARMA);
        \Illuminate\Support\Facades\Http::fakeSequence('routing.openstreetmap.de/*')
            ->push('', 500)
            ->push(['code' => 'NoRoute', 'message' => 'Impossible route'], 400);
        $q = '/api/route?from_lat=-4.2634&from_lng=15.2429&to_lat=-4.269&to_lng=15.283';

        $this->getJson($q, $this->memberHeaders())->assertStatus(503);
        $this->getJson($q, $this->memberHeaders())->assertUnprocessable(); // la panne n'a pas été gardée en cache
        $this->getJson('/api/route?from_lat=-4.26', $this->memberHeaders())->assertUnprocessable()->assertJsonValidationErrors(['from_lng', 'to_lat', 'to_lng']);
    }

    public function test_comparer_le_meme_medicament_dans_toutes_les_pharmacies(): void
    {
        AppContext::use(AppContext::PHARMA);
        $a = $this->seller(); $b = $this->seller(); $c = $this->seller();
        $a->shop->update(['latitude' => -4.2634, 'longitude' => 15.2429]);
        $b->shop->update(['latitude' => -4.7761, 'longitude' => 11.8635]); // Pointe-Noire
        $pa = $this->productOf($a, ['name' => 'Doliprane', 'dosage' => '500 mg', 'price' => 1500, 'stock' => 10]);
        $this->productOf($b, ['name' => '  doliprane ', 'dosage' => '500 mg', 'price' => 1200, 'stock' => 4]);
        $this->productOf($c, ['name' => 'Doliprane', 'dosage' => '500 mg', 'price' => 900, 'stock' => 0]);   // rupture : en dernier
        $this->productOf($c, ['name' => 'Doliprane', 'dosage' => '1000 mg', 'price' => 2000, 'stock' => 5]); // autre dosage : exclu
        $this->productOf($c, ['name' => 'Coartem', 'price' => 3000, 'barcode' => '3400930000', 'stock' => 5]);
        $code = $this->productOf($a, ['name' => 'Coartem 20/120', 'price' => 3200, 'barcode' => '3400930000', 'stock' => 5]); // même code-barres
        $hidden = $this->seller();
        $this->productOf($hidden, ['name' => 'Doliprane', 'dosage' => '500 mg', 'price' => 100, 'stock' => 9]);
        $hidden->shop->forceFill(['account_status' => 'suspended'])->save(); // pharmacie suspendue : invisible

        $r = $this->getJson("/api/products/{$pa->id}/offers", $this->memberHeaders())->assertOk()
            ->assertJsonPath('summary.pharmacies', 3)->assertJsonPath('summary.in_stock', 2)
            ->assertJsonPath('summary.min_price', 1200)->assertJsonPath('summary.max_price', 1500);
        $this->assertSame([1200.0, 1500.0, 900.0], array_map('floatval', array_column($r->json('offers'), 'price')));
        $this->assertArrayNotHasKey('user', $r->json('offers.0'));

        // Autour de moi (Brazzaville) : la plus proche d'abord, distance calculée.
        $near = $this->getJson("/api/products/{$pa->id}/offers?lat=-4.27&lng=15.25&sort=distance", $this->memberHeaders())->assertOk();
        $this->assertSame($a->shop->id, $near->json('offers.0.shop.id'));
        $this->assertLessThan(2, $near->json('offers.0.distance_km'));
        $this->getJson("/api/products/{$pa->id}/offers?lat=abc&lng=1", $this->memberHeaders())->assertUnprocessable();

        $this->getJson("/api/products/{$code->id}/offers", $this->memberHeaders())->assertJsonPath('summary.pharmacies', 2);

        // Les cartes de la recherche annoncent la comparaison.
        $browse = $this->getJson('/api/products/browse?q=Doliprane', $this->memberHeaders())->assertOk();
        $card = collect($browse->json('data'))->firstWhere('id', $pa->id);
        $this->assertSame(['pharmacies' => 3, 'in_stock' => 2, 'min_price' => 1200], array_map(fn ($v) => is_float($v) ? (int) $v : $v, $card['comparison']));
    }

    public function test_shopx_reste_public(): void
    {
        $this->productOf($this->seller(), ['name' => 'Chemise']);
        $this->getJson('/api/shops', ['Accept' => 'application/json'])->assertOk()->assertJsonCount(1);
        $this->getJson('/api/products/browse', ['Accept' => 'application/json'])->assertOk();
    }
}
