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

/** Abonnements des pharmacies (§13) : offres, activation, renouvellement, suspension, échéances, certification. */
class SubscriptionTest extends PharmaTestCase
{
    use CreatesShopData;

    private function as(string $role): array
    {
        $staff = StaffUser::create(['name' => $role, 'email' => $role . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    private function plan(array $attrs = []): SubscriptionPlan
    {
        return SubscriptionPlan::create($attrs + ['name' => 'Essentiel', 'price' => 25000, 'duration_months' => 1, 'features' => ['Fiche publique', 'Réservations']]);
    }

    /** Pharmacie certifiée (seuil abaissé à 1 produit pour le test). */
    private function certifiedShop()
    {
        config(['pharma.certification_min_products' => 1]);
        $seller = $this->seller();
        $this->productOf($seller);

        return $seller->shop->fresh();
    }

    public function test_activation_renouvellement_et_echeance(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->certifiedShop();
        $plan = $this->plan(['duration_months' => 3]);
        $h = $this->as('finance');

        $id = $this->postJson('/api/backoffice/subscriptions', ['shop_id' => $shop->id, 'plan_id' => $plan->id, 'started_at' => '2026-12-01', 'amount' => 75000, 'method' => 'mtn_momo', 'reference' => 'MP2612'], $h)
            ->assertCreated()->assertJsonPath('subscription.ends_at', '2027-03-01')->json('subscription.id');
        // Une seule souscription en cours par pharmacie.
        $this->postJson('/api/backoffice/subscriptions', ['shop_id' => $shop->id, 'plan_id' => $plan->id], $h)->assertUnprocessable();

        // Renouvellement : paiement obligatoire, l'échéance repart de l'échéance actuelle.
        $this->postJson("/api/backoffice/subscriptions/{$id}/renew", [], $h)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson("/api/backoffice/subscriptions/{$id}/renew", ['amount' => 75000, 'method' => 'airtel_money'], $h)->assertOk()->assertJsonPath('subscription.ends_at', '2027-06-01');
        $this->getJson("/api/backoffice/subscriptions/{$id}", $h)->assertOk()->assertJsonCount(2, 'subscription.payments')->assertJsonPath('subscription.total_paid', 150000);

        // Suspension (motif) puis réactivation.
        $this->patchJson("/api/backoffice/subscriptions/{$id}/status", ['status' => 'suspended'], $h)->assertUnprocessable();
        $this->patchJson("/api/backoffice/subscriptions/{$id}/status", ['status' => 'suspended', 'reason' => 'Impayé'], $h)->assertOk();
        $this->patchJson("/api/backoffice/subscriptions/{$id}/status", ['status' => 'active', 'reason' => 'Régularisé'], $h)->assertOk();

        // Échéance dépassée : expiré par la tâche quotidienne.
        Subscription::whereKey($id)->update(['ends_at' => now()->subDay()]);
        $this->artisan('subscriptions:expire')->assertSuccessful();
        $this->assertSame('expired', Subscription::find($id)->status);
        $this->getJson('/api/backoffice/dashboard', $this->as('super_admin'))->assertJsonPath('kpis.subscriptions_active', 0);
    }

    public function test_tout_abonnement_exige_la_certification(): void
    {
        AppContext::use(AppContext::PHARMA);
        config(['pharma.certification_min_products' => 2]);
        $seller = $this->seller();
        $premium = $this->plan(['name' => 'Premium']);
        $h = $this->as('commercial');

        $this->postJson('/api/backoffice/subscriptions', ['shop_id' => $seller->shop->id, 'plan_id' => $premium->id], $h)->assertUnprocessable()->assertJsonPath('message', 'Abonnement réservé aux pharmacies certifiées (2 produits en vente).');
        $this->productOf($seller);
        $this->productOf($seller); // certifiée : abonnement attribué automatiquement
        $this->assertSame(1, Subscription::where('shop_id', $seller->shop->id)->where('status', 'active')->count());
        $this->postJson('/api/backoffice/subscriptions', ['shop_id' => $seller->shop->id, 'plan_id' => $premium->id], $h)->assertUnprocessable()->assertJsonPath('message', 'Cette pharmacie a déjà un abonnement en cours.');
    }

    public function test_offres_et_permissions(): void
    {
        $support = $this->as('support'); // ni subscriptions.view ni manage
        $this->getJson('/api/backoffice/subscriptions', $support)->assertForbidden();

        $admin = $this->as('admin_general'); // consultation seulement
        $this->getJson('/api/backoffice/subscription-plans', $admin)->assertOk();
        $this->postJson('/api/backoffice/subscription-plans', ['name' => 'X', 'price' => 1, 'duration_months' => 1], $admin)->assertForbidden();

        $finance = $this->as('finance');
        $id = $this->postJson('/api/backoffice/subscription-plans', ['name' => 'Annuel', 'price' => 250000, 'duration_months' => 12, 'features' => ['Tout inclus']], $finance)->assertCreated()->json('plan.id');
        $this->postJson('/api/backoffice/subscription-plans', ['name' => 'Bizarre', 'price' => 1, 'duration_months' => 7], $finance)->assertUnprocessable();
        $this->patchJson("/api/backoffice/subscription-plans/{$id}", ['active' => false], $finance)->assertOk();
        // Offre désactivée : plus souscriptible.
        AppContext::use(AppContext::PHARMA);
        $shop = $this->certifiedShop();
        $this->postJson('/api/backoffice/subscriptions', ['shop_id' => $shop->id, 'plan_id' => $id], $finance)->assertUnprocessable();
    }

    public function test_l_officine_consulte_son_abonnement_et_seulement_le_sien(): void
    {
        AppContext::use(AppContext::PHARMA);
        $a = $this->seller()->shop;
        $b = $this->seller()->shop;
        Subscription::create(['shop_id' => $a->id, 'plan_id' => $this->plan()->id, 'status' => 'active', 'started_at' => now(), 'ends_at' => now()->addMonth()]);
        $staff = StaffUser::create(['name' => 'Titulaire', 'email' => 't' . uniqid() . '@officine.test', 'password' => 'MotDePasse123', 'role_id' => null]);
        StaffPharmacy::create(['staff_user_id' => $staff->id, 'shop_id' => $a->id, 'role_id' => Role::where('slug', 'titulaire')->value('id')]);
        $this->app['auth']->forgetGuards();
        $h = $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));

        $this->getJson("/api/backoffice/officine/{$a->id}/subscription", $h)->assertOk()->assertJsonPath('subscription.plan.name', 'Essentiel');
        $this->getJson("/api/backoffice/officine/{$b->id}/subscription", $h)->assertForbidden();
        $this->getJson('/api/backoffice/subscriptions', $h)->assertForbidden();
    }
}
