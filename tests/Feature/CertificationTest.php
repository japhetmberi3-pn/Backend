<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Shop;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Certification PharmaConnect : automatique à 50 produits en vente, retirée sous le seuil. */
class CertificationTest extends PharmaTestCase
{
    use CreatesShopData;

    public function test_certifiee_au_50e_produit_en_vente_avec_notification(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $this->productOf($seller, ['name' => 'Archivé'])->forceFill(['archived_at' => now()])->save(); // ne compte pas
        for ($i = 1; $i <= 49; $i++) {
            $this->productOf($seller, ['name' => "Produit {$i}"]);
        }
        $this->assertNull($seller->shop->fresh()->certified_at);

        $this->productOf($seller, ['name' => 'Produit 50']);

        $this->assertNotNull($seller->shop->fresh()->certified_at);
        $this->assertSame(1, $seller->notifications()->count()); // une seule notification : obtenue
        $this->assertSame('certification', $seller->notifications()->first()->data['type']);
        $this->assertTrue($seller->notifications()->first()->data['granted']);
        // Visible sur la fiche publique.
        $this->assertNotNull($this->getJson("/api/shops/{$seller->shop->id}", $this->pharmaHeaders())->json('certified_at'));
    }

    public function test_retiree_sous_le_seuil_puis_rendue(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 3]);
        $seller = $this->seller();
        $products = collect(range(1, 3))->map(fn ($i) => $this->productOf($seller, ['name' => "P{$i}"]));
        $this->assertNotNull($seller->shop->fresh()->certified_at);

        $products[0]->forceFill(['archived_at' => now()])->save();
        $this->assertNull($seller->shop->fresh()->certified_at);
        $this->assertContains(false, $seller->notifications()->get()->pluck('data.granted')->all()); // « retirée » notifiée

        $products[0]->forceFill(['archived_at' => null])->save();
        $this->assertNotNull($seller->shop->fresh()->certified_at);

        $products[1]->delete();
        $this->assertNull($seller->shop->fresh()->certified_at);
    }

    public function test_la_commande_de_mise_en_place_certifie_les_pharmacies_existantes(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 2]);
        $seller = $this->seller();
        $this->productOf($seller);
        $this->productOf($seller);
        Shop::whereKey($seller->shop->id)->update(['certified_at' => null]); // état d'avant la fonctionnalité

        $this->artisan('certifications:refresh')->assertSuccessful();
        $this->assertNotNull($seller->shop->fresh()->certified_at);
    }

    public function test_le_back_office_affiche_la_progression(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 5]);
        $seller = $this->seller();
        $this->productOf($seller);
        $this->productOf($seller);
        $staff = \App\Models\Backoffice\StaffUser::create(['name' => 'S', 'email' => 's' . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => \App\Models\Backoffice\Role::where('slug', 'super_admin')->value('id')]);
        $token = $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token');
        $h = $this->backofficeHeaders($token);

        $this->getJson("/api/backoffice/pharmacies/{$seller->shop->id}", $h)->assertOk()
            ->assertJsonPath('certification.products_on_sale', 2)->assertJsonPath('certification.threshold', 5)->assertJsonPath('certification.certified_at', null);
        $this->getJson("/api/backoffice/officine/{$seller->shop->id}/dashboard", $h)->assertOk()->assertJsonPath('certification.products_on_sale', 2);
        $this->getJson('/api/backoffice/pharmacies?certified=0', $h)->assertJsonPath('total', 1);
        $this->getJson('/api/backoffice/dashboard', $h)->assertJsonPath('kpis.pharmacies_certified', 0);
    }
}
