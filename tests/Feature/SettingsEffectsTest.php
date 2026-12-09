<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use App\Models\EmailLog;
use App\Models\PendingEmail;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Settings;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Chaque paramètre du back-office agit réellement sur la plateforme. */
class SettingsEffectsTest extends PharmaTestCase
{
    use CreatesShopData;

    private function set(array $values): void
    {
        AppContext::use(AppContext::PHARMA);
        Settings::put($values);
    }

    private function order(array $items, string $type = 'purchase')
    {
        $extra = $type === 'delivery' ? ['recipient_name' => 'A', 'phone' => '060000000', 'city' => 'Brazzaville', 'neighborhood' => 'Bacongo', 'address' => '1 rue X', 'delivery_date' => now()->addDay()->toDateString(), 'delivery_time' => '10:00'] : [];

        return $this->actingAs($this->client(), 'sanctum')->postJson('/api/orders', ['order_type' => $type, 'payment_method' => 'cash_on_delivery', 'items' => $items] + $extra, $this->pharmaHeaders());
    }

    public function test_maintenance_suspend_commandes_et_inscriptions(): void
    {
        AppContext::use(AppContext::PHARMA);
        $p = $this->productOf($this->seller());
        $this->set(['maintenance_mode' => true]);

        $this->order([['product_id' => $p->id, 'quantity' => 1]])->assertStatus(503);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/register', ['name' => 'A', 'email' => 'a@a.cg', 'password' => 'motdepasse1'], $this->pharmaHeaders())->assertStatus(503);
        $this->getJson('/api/site', $this->pharmaHeaders())->assertJsonPath('settings.maintenance_mode', true);
    }

    public function test_inscriptions_fermees_par_type(): void
    {
        $this->set(['pharmacy_registration_open' => false]);
        $this->postJson('/api/register', ['name' => 'Ph', 'email' => 'ph@a.cg', 'password' => 'motdepasse1', 'role' => 'vendeur'], $this->pharmaHeaders())->assertForbidden();
        $this->postJson('/api/register', ['name' => 'Cl', 'email' => 'cl@a.cg', 'password' => 'motdepasse1'], $this->pharmaHeaders())->assertCreated();

        $this->set(['client_registration_open' => false]);
        $this->postJson('/api/register', ['name' => 'Cl2', 'email' => 'cl2@a.cg', 'password' => 'motdepasse1'], $this->pharmaHeaders())->assertForbidden();
    }

    public function test_livraison_quantite_maximale_et_montant_minimum(): void
    {
        AppContext::use(AppContext::PHARMA);
        $p = $this->productOf($this->seller(), ['price' => 1000, 'stock' => 100]);
        $this->set(['delivery_enabled' => false, 'max_quantity_per_item' => 3, 'min_order_amount' => 2500]);

        $this->order([['product_id' => $p->id, 'quantity' => 3]], 'delivery')->assertUnprocessable()->assertJsonValidationErrors('order_type');
        $this->order([['product_id' => $p->id, 'quantity' => 4]])->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
        $this->order([['product_id' => $p->id, 'quantity' => 2]])->assertUnprocessable()->assertJsonPath('message', 'Montant minimum d’une commande : 2 500 FCFA.');
        $this->order([['product_id' => $p->id, 'quantity' => 3]])->assertCreated();
    }

    public function test_e_mails_de_commande_desactives(): void
    {
        AppContext::use(AppContext::PHARMA);
        $p = $this->productOf($this->seller());
        $this->set(['order_emails_enabled' => false]);

        $this->order([['product_id' => $p->id, 'quantity' => 1]])->assertCreated();
        $this->assertSame(0, EmailLog::count() + PendingEmail::count());
    }

    public function test_seuils_de_stock_et_de_peremption(): void
    {
        AppContext::use(AppContext::PHARMA);
        $this->assertSame('Stock faible', \App\Models\StockReport::state(4));
        $this->set(['low_stock_threshold' => 3, 'expiry_alert_days' => 30]);
        $this->assertSame('En stock', \App\Models\StockReport::state(4));
        $this->assertSame(30, \App\Models\ProductBatch::alertDays());
    }

    public function test_rappels_d_abonnement_personnalises(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $plan = SubscriptionPlan::create(['name' => 'Essentiel', 'price' => 1000, 'duration_months' => 1]);
        Subscription::create(['shop_id' => $seller->shop->id, 'plan_id' => $plan->id, 'status' => 'active', 'started_at' => now(), 'ends_at' => now()->addDays(25)]);

        $this->artisan('subscriptions:remind')->assertSuccessful();
        $this->assertSame(0, $seller->notifications()->count()); // 25 j : hors des paliers 15/7/1
        $this->set(['subscription_reminder_days' => '30, 3']);
        $this->artisan('subscriptions:remind')->assertSuccessful();
        $this->assertSame(1, $seller->notifications()->count());
    }

    public function test_securite_du_back_office(): void
    {
        $this->set(['backoffice_session_minutes' => 30, 'backoffice_max_login_attempts' => 3]);
        $staff = StaffUser::create(['name' => 'A', 'email' => 'sec@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', 'support')->value('id')]);

        $expires = $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('expires_at');
        $this->assertEqualsWithDelta(30, now()->diffInMinutes(\Illuminate\Support\Carbon::parse($expires)), 1);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'faux'], $this->backofficeHeaders())->assertUnprocessable();
        }
        $this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertStatus(429);
    }

    public function test_la_page_parametres_expose_les_groupes_et_valide(): void
    {
        $staff = StaffUser::create(['name' => 'T', 'email' => 'tech@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', 'technique')->value('id')]);
        $h = $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));

        $res = $this->getJson('/api/backoffice/settings', $h)->assertOk();
        $this->assertCount(count(Settings::DEFINITIONS), $res->json('definitions'));
        $this->assertCount(7, $res->json('groups'));
        $this->patchJson('/api/backoffice/settings', ['subscription_reminder_days' => 'quinze'], $h)->assertUnprocessable();
        $this->patchJson('/api/backoffice/settings', ['social_facebook' => 'http://pas-https.cg'], $h)->assertUnprocessable();
        $this->patchJson('/api/backoffice/settings', ['delivery_enabled' => false, 'company_rccm' => 'CG-BZV-01-2026-B12-00001'], $h)->assertOk()->assertJsonPath('values.delivery_enabled', false);
        $this->getJson('/api/site', $this->pharmaHeaders())->assertJsonPath('settings.delivery_enabled', false)->assertJsonPath('settings.company_rccm', 'CG-BZV-01-2026-B12-00001');
    }
}
