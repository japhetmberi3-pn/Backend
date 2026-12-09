<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Certification = abonnement : au seuil de produits en vente, la pharmacie reçoit automatiquement
 * un abonnement actif sur l'offre « attribuée à la certification ». Le reste est géré par MUZAYA.
 */
class CertificationSubscriptionTest extends PharmaTestCase
{
    use CreatesShopData;

    public function test_la_certification_attribue_l_abonnement_de_l_offre_par_defaut(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 2]);
        SubscriptionPlan::create(['name' => 'Essentiel', 'price' => 25000, 'duration_months' => 1]);
        $default = SubscriptionPlan::create(['name' => 'Certifiée', 'price' => 60000, 'duration_months' => 3, 'is_default' => true]);
        $seller = $this->seller();

        $this->productOf($seller);
        $this->assertSame(0, Subscription::count());
        $this->productOf($seller); // certifiée

        $sub = Subscription::where('shop_id', $seller->shop->id)->firstOrFail();
        $this->assertSame($default->id, $sub->plan_id);
        $this->assertSame('active', $sub->status);
        $this->assertSame(now()->addMonthsNoOverflow(3)->toDateString(), $sub->ends_at->toDateString());
        $this->assertStringContainsString('abonnement « Certifiée » est activé', $seller->notifications()->first()->data['message']);

        // Le pharmacien le consulte ; il ne paie rien lui-même.
        $this->actingAs($seller, 'sanctum')->getJson('/api/shop/subscription', $this->pharmaHeaders())->assertOk()
            ->assertJsonPath('subscription.plan.name', 'Certifiée')->assertJsonMissingPath('plans')->assertJsonMissingPath('payment');
        $this->actingAs($seller, 'sanctum')->postJson('/api/shop/subscription', [], $this->pharmaHeaders())->assertStatus(405);
    }

    public function test_pas_de_doublon_ni_de_recreation_d_un_abonnement_resilie(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 1]);
        SubscriptionPlan::create(['name' => 'Essentiel', 'price' => 25000, 'duration_months' => 1]);
        $seller = $this->seller();
        $product = $this->productOf($seller);
        $this->assertSame(1, Subscription::count());

        // Certification perdue puis retrouvée : pas de second abonnement.
        $product->forceFill(['archived_at' => now()])->save();
        $product->forceFill(['archived_at' => null])->save();
        $this->assertSame(1, Subscription::count());

        // Résilié par MUZAYA : pas recréé par la tâche quotidienne.
        Subscription::query()->update(['status' => 'cancelled']);
        $this->artisan('certifications:refresh')->assertSuccessful();
        $this->assertSame(1, Subscription::count());
    }

    public function test_pharmacies_certifiees_avant_la_creation_des_offres_rattrapees(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 1]);
        $seller = $this->seller();
        $this->productOf($seller); // certifiée, mais aucune offre n'existe encore
        $this->assertNotNull($seller->shop->fresh()->certified_at);
        $this->assertSame(0, Subscription::count());

        SubscriptionPlan::create(['name' => 'Essentiel', 'price' => 25000, 'duration_months' => 1]);
        $this->artisan('certifications:refresh')->assertSuccessful();
        $this->assertSame(1, Subscription::where('shop_id', $seller->shop->id)->count());
    }

    public function test_une_seule_offre_par_defaut_et_officine_en_consultation(): void
    {
        AppContext::use(AppContext::PHARMA);
        $staff = StaffUser::create(['name' => 'F', 'email' => 'f' . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', 'finance')->value('id')]);
        $h = $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));

        $a = $this->postJson('/api/backoffice/subscription-plans', ['name' => 'A', 'price' => 1000, 'duration_months' => 1, 'is_default' => true], $h)->json('plan.id');
        $b = $this->postJson('/api/backoffice/subscription-plans', ['name' => 'B', 'price' => 2000, 'duration_months' => 1, 'is_default' => true], $h)->json('plan.id');
        $this->assertFalse(SubscriptionPlan::find($a)->is_default);
        $this->assertTrue(SubscriptionPlan::find($b)->is_default);
        $this->getJson('/api/backoffice/subscription-plans', $h)->assertJsonPath('default_plan_id', $b);

        // Espace officine : consultation seulement.
        $shop = $this->seller()->shop;
        $titulaire = StaffUser::create(['name' => 'T', 'email' => 't' . uniqid() . '@officine.test', 'password' => 'MotDePasse123', 'role_id' => null]);
        StaffPharmacy::create(['staff_user_id' => $titulaire->id, 'shop_id' => $shop->id, 'role_id' => Role::where('slug', 'titulaire')->value('id')]);
        $this->app['auth']->forgetGuards();
        $th = $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $titulaire->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
        $this->getJson("/api/backoffice/officine/{$shop->id}/subscription", $th)->assertOk()->assertJsonPath('subscription', null);
        $this->postJson("/api/backoffice/officine/{$shop->id}/subscription", [], $th)->assertStatus(405);
    }
}
