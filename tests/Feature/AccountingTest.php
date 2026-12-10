<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Expense;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Comptabilité de l'officine : recettes (caisse + commandes), dépenses, résultat, trésorerie,
 * exports, paramètres (catégories, comptes, exercice, clôture), droits et isolation.
 */
class AccountingTest extends PharmaTestCase
{
    use CreatesShopData;

    private function pharmacy(): array
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $p = $this->productOf($seller, ['name' => 'Doliprane', 'price' => 1500, 'stock' => 50]);

        return [$seller->shop, $p];
    }

    private function staff(int $shopId, string $role): array
    {
        $this->app['auth']->forgetGuards();
        $s = StaffUser::create(['name' => 'Agent ' . $role, 'email' => $role . uniqid() . '@officine.test', 'password' => 'MotDePasse123', 'role_id' => null]);
        StaffPharmacy::create(['staff_user_id' => $s->id, 'shop_id' => $shopId, 'role_id' => Role::where('slug', $role)->value('id')]);
        $token = $this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token');

        return $this->backofficeHeaders($token);
    }

    private function ids(string $base, array $h): array
    {
        $s = $this->getJson("{$base}/settings", $h)->assertOk();

        return [
            collect($s->json('categories'))->firstWhere('name', 'Loyer')['id'],
            collect($s->json('accounts'))->firstWhere('method_key', 'cash')['id'],
            collect($s->json('accounts'))->firstWhere('method_key', 'mtn')['id'],
        ];
    }

    public function test_recettes_de_la_caisse_depenses_resultat_et_tresorerie(): void
    {
        [$shop, $p] = $this->pharmacy();
        $cash = "/api/backoffice/officine/{$shop->id}/cash";
        $base = "/api/backoffice/officine/{$shop->id}/accounting";
        $owner = $this->staff($shop->id, 'titulaire');

        // Deux ventes au comptoir : 3 000 en espèces, 1 500 par MTN ; une troisième annulée (hors recettes).
        $this->postJson("{$cash}/open", ['opening_float' => 0], $owner)->assertCreated();
        $this->postJson("{$cash}/sales", ['items' => [['product_id' => $p->id, 'quantity' => 2]], 'payment_method' => 'cash'], $owner)->assertCreated();
        $this->postJson("{$cash}/sales", ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'mtn', 'payment_reference' => 'MP1'], $owner)->assertCreated();
        $x = $this->postJson("{$cash}/sales", ['items' => [['product_id' => $p->id, 'quantity' => 4]], 'payment_method' => 'cash'], $owner)->json('sale.id');
        $this->postJson("{$cash}/sales/{$x}/cancel", ['reason' => 'Erreur'], $owner)->assertOk();

        [$rent, $cashAccount] = $this->ids($base, $owner);
        $this->patchJson("{$base}/accounts/{$cashAccount}", ['opening_balance' => 10000], $owner)->assertOk();

        // Dépense : contrôles puis saisie.
        $expense = ['date' => now()->toDateString(), 'expense_category_id' => $rent, 'accounting_account_id' => $cashAccount, 'label' => 'Loyer de décembre', 'amount' => 2000, 'supplier' => 'M. Okemba'];
        $this->postJson("{$base}/expenses", ['date' => now()->addDay()->toDateString()] + $expense, $owner)->assertUnprocessable()->assertJsonValidationErrors(['date']);
        $this->postJson("{$base}/expenses", ['amount' => 0] + $expense, $owner)->assertUnprocessable()->assertJsonValidationErrors(['amount']);
        $this->postJson("{$base}/expenses", $expense, $owner)->assertCreated()->assertJsonPath('expense.recorded_by', 'Agent titulaire');

        $s = $this->getJson("{$base}/summary", $owner)->assertOk();
        $s->assertJsonPath('revenue', 4500)->assertJsonPath('expenses', 2000)->assertJsonPath('result', 2500);
        $this->assertSame(4500, collect($s->json('revenue_by_source'))->firstWhere('key', 'comptoir')['total']);
        $this->assertSame(2000, collect($s->json('expenses_by_category'))->firstWhere('label', 'Loyer')['total']);
        // Caisse : 10 000 (ouverture) + 3 000 (ventes en espèces) − 2 000 (loyer) = 11 000 ; MTN : 1 500.
        $accounts = collect($s->json('treasury.accounts'))->keyBy('name');
        $this->assertSame(11000, $accounts['Caisse (espèces)']['balance']);
        $this->assertSame(1500, $accounts['MTN Mobile Money']['balance']);
        $this->assertSame(12500, $s->json('treasury.total'));

        // Journal : 3 écritures, cumul final = résultat ; exports CSV (Excel) et PDF.
        $j = $this->getJson("{$base}/journal", $owner)->assertOk();
        $this->assertCount(3, $j->json('entries'));
        $this->assertSame(2500, collect($j->json('entries'))->last()['balance']);
        $csv = $this->get("{$base}/journal?format=csv", $owner)->assertOk();
        $this->assertStringContainsString('Loyer de décembre', $csv->getContent());
        $this->assertSame('application/pdf', $this->get("{$base}/journal?format=pdf", $owner)->assertOk()->headers->get('Content-Type'));
        $this->assertSame('application/pdf', $this->get("{$base}/result.pdf", $owner)->assertOk()->headers->get('Content-Type'));
        $this->assertTrue(StaffAuditLog::where('shop_id', $shop->id)->where('action', 'officine.expense.recorded')->exists());
    }

    public function test_annulation_cloture_de_periode_et_reference_obligatoire(): void
    {
        [$shop] = $this->pharmacy();
        $base = "/api/backoffice/officine/{$shop->id}/accounting";
        $owner = $this->staff($shop->id, 'titulaire');
        [$rent, $cashAccount] = $this->ids($base, $owner);
        $old = ['date' => now()->subDays(10)->toDateString(), 'expense_category_id' => $rent, 'accounting_account_id' => $cashAccount, 'label' => 'Loyer', 'amount' => 5000];
        $id = $this->postJson("{$base}/expenses", $old, $owner)->assertCreated()->json('expense.id');

        // Annulation : motif obligatoire, puis exclue des totaux.
        $this->postJson("{$base}/expenses/{$id}/cancel", [], $owner)->assertUnprocessable();
        $this->postJson("{$base}/expenses/{$id}/cancel", ['reason' => 'Doublon'], $owner)->assertOk()->assertJsonPath('expense.status', 'cancelled');
        $this->getJson("{$base}/summary", $owner)->assertJsonPath('expenses', 0);
        $id2 = $this->postJson("{$base}/expenses", $old, $owner)->assertCreated()->json('expense.id');

        // Clôture : impossible dans le futur ; une fois clôturée, ni saisie ni annulation avant cette date.
        $this->patchJson("{$base}/settings", ['locked_until' => now()->toDateString()], $owner)->assertUnprocessable();
        $this->patchJson("{$base}/settings", ['locked_until' => now()->subDays(5)->toDateString(), 'reference_required_above' => 50000, 'fiscal_year_start_month' => 7], $owner)->assertOk();
        $this->postJson("{$base}/expenses", $old, $owner)->assertUnprocessable()->assertJsonValidationErrors(['date']);
        $this->postJson("{$base}/expenses/{$id2}/cancel", ['reason' => 'Trop tard'], $owner)->assertUnprocessable();

        // Au-delà du seuil, n° de facture obligatoire.
        $big = ['date' => now()->toDateString(), 'amount' => 80000] + $old;
        $this->postJson("{$base}/expenses", $big, $owner)->assertUnprocessable()->assertJsonValidationErrors(['reference']);
        $this->postJson("{$base}/expenses", $big + ['reference' => 'FAC-2026-118'], $owner)->assertCreated();

        // Exercice commençant en juillet : la période par défaut part du 1er juillet.
        $start = $this->getJson("{$base}/summary", $owner)->json('fiscal_year_start');
        $this->assertStringEndsWith('-07-01', $start);
    }

    public function test_parametres_categories_et_comptes(): void
    {
        [$shop] = $this->pharmacy();
        $base = "/api/backoffice/officine/{$shop->id}/accounting";
        $owner = $this->staff($shop->id, 'titulaire');
        [, $cashAccount] = $this->ids($base, $owner);

        $cat = $this->postJson("{$base}/categories", ['name' => 'Formation du personnel'], $owner)->assertCreated()->json('category.id');
        $this->postJson("{$base}/categories", ['name' => 'Formation du personnel'], $owner)->assertUnprocessable();
        $this->patchJson("{$base}/categories/{$cat}", ['active' => false], $owner)->assertOk();
        // Catégorie désactivée : plus utilisable pour une nouvelle dépense.
        $this->postJson("{$base}/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $cat, 'accounting_account_id' => $cashAccount, 'label' => 'Stage', 'amount' => 100], $owner)
            ->assertUnprocessable()->assertJsonValidationErrors(['expense_category_id']);

        $this->postJson("{$base}/accounts", ['name' => 'Banque BGFI', 'type' => 'bank', 'opening_balance' => 250000], $owner)->assertCreated();
        // Le compte de la caisse ne peut pas être désactivé.
        $this->patchJson("{$base}/accounts/{$cashAccount}", ['active' => false], $owner)->assertUnprocessable();
        $this->assertContains('Banque BGFI', collect($this->getJson("{$base}/settings", $owner)->json('accounts'))->pluck('name')->all());
    }

    public function test_droits_et_isolation_entre_pharmacies(): void
    {
        [$shopA] = $this->pharmacy();
        [$shopB] = $this->pharmacy();
        $a = "/api/backoffice/officine/{$shopA->id}/accounting";
        $b = "/api/backoffice/officine/{$shopB->id}/accounting";
        $ownerB = $this->staff($shopB->id, 'titulaire');
        [$rentB, $cashB] = $this->ids($b, $ownerB);
        $expB = $this->postJson("{$b}/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $rentB, 'accounting_account_id' => $cashB, 'label' => 'Loyer B', 'amount' => 900], $ownerB)->json('expense.id');

        // Comptable : consulte et saisit, mais ne paramètre pas.
        $accountant = $this->staff($shopA->id, 'comptable');
        [$rentA, $cashA] = $this->ids($a, $accountant);
        $this->getJson("{$a}/summary", $accountant)->assertOk();
        $this->postJson("{$a}/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $rentA, 'accounting_account_id' => $cashA, 'label' => 'Électricité', 'amount' => 300], $accountant)->assertCreated();
        $this->patchJson("{$a}/settings", ['locked_until' => now()->subDay()->toDateString()], $accountant)->assertForbidden();
        $this->postJson("{$a}/categories", ['name' => 'Divers'], $accountant)->assertForbidden();

        // Isolation : catégorie, compte et dépense de B refusés depuis A ; B inaccessible.
        $this->postJson("{$a}/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $rentB, 'accounting_account_id' => $cashB, 'label' => 'Pirate', 'amount' => 1], $accountant)
            ->assertUnprocessable()->assertJsonValidationErrors(['expense_category_id', 'accounting_account_id']);
        $this->postJson("{$a}/expenses/{$expB}/cancel", ['reason' => 'Pirate'], $accountant)->assertNotFound();
        $this->getJson("{$b}/summary", $accountant)->assertForbidden();
        $this->assertSame('recorded', Expense::find($expB)->status);
        $this->assertSame(['Électricité'], collect($this->getJson("{$a}/expenses", $accountant)->json('data'))->pluck('label')->all());

        // Caissier et préparateur : pas d'accès à la comptabilité.
        $this->getJson("{$a}/summary", $this->staff($shopA->id, 'caissier'))->assertForbidden();
        $this->getJson("{$a}/summary", $this->staff($shopA->id, 'preparateur'))->assertForbidden();
    }

    private function platformHeaders(string $role): array
    {
        $this->app['auth']->forgetGuards();
        $s = StaffUser::create(['name' => 'MUZAYA ' . $role, 'email' => $role . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
        $token = $this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token');

        return $this->backofficeHeaders($token);
    }

    public function test_vue_consolidee_muzaya_de_toutes_les_officines(): void
    {
        [$a, $p] = $this->pharmacy();
        AppContext::use(AppContext::PHARMA);
        $b = $this->seller()->shop;
        $owner = $this->staff($a->id, 'titulaire');
        $cash = "/api/backoffice/officine/{$a->id}/cash";
        $this->postJson("{$cash}/open", ['opening_float' => 0], $owner)->assertCreated();
        $this->postJson("{$cash}/sales", ['items' => [['product_id' => $p->id, 'quantity' => 2]], 'payment_method' => 'cash'], $owner)->assertCreated();
        [$rent, $cashAccount] = $this->ids("/api/backoffice/officine/{$a->id}/accounting", $owner);
        $this->postJson("/api/backoffice/officine/{$a->id}/accounting/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $rent, 'accounting_account_id' => $cashAccount, 'label' => 'Loyer', 'amount' => 1000], $owner)->assertCreated();

        // Le menu MUZAYA : le super administrateur et le responsable financier voient la vue consolidée.
        $finance = $this->platformHeaders('finance');
        $this->getJson('/api/backoffice/me', $finance)->assertOk()->assertJsonFragment(['accounting.view']);
        $r = $this->getJson('/api/backoffice/accounting', $finance)->assertOk()
            ->assertJsonPath('totals.revenue', 3000)->assertJsonPath('totals.expenses', 1000)->assertJsonPath('totals.result', 2000)
            ->assertJsonPath('totals.counter', 3000)->assertJsonPath('totals.pharmacies', 2);
        $rowA = collect($r->json('pharmacies'))->firstWhere('id', $a->id);
        $this->assertSame([3000, 1000, 2000, 2000], [$rowA['revenue'], $rowA['expenses'], $rowA['result'], $rowA['treasury']]);
        $this->assertSame(0, collect($r->json('pharmacies'))->firstWhere('id', $b->id)['revenue']);
        $this->getJson('/api/backoffice/accounting', $this->platformHeaders('super_admin'))->assertOk();
        $this->app['auth']->forgetGuards(); // le garde garde en mémoire le dernier compte connecté

        // Depuis la vue consolidée, le responsable financier ouvre la comptabilité et la caisse d'une officine, en lecture seule.
        $this->getJson("/api/backoffice/officine/{$a->id}/accounting/summary", $finance)->assertOk()->assertJsonPath('revenue', 3000);
        $this->getJson("/api/backoffice/officine/{$a->id}/cash", $finance)->assertOk();
        $this->postJson("/api/backoffice/officine/{$a->id}/accounting/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $rent, 'accounting_account_id' => $cashAccount, 'label' => 'X', 'amount' => 10], $finance)->assertForbidden();
        $this->postJson("{$cash}/close", ['counted_cash' => 0], $finance)->assertForbidden();

        // Export CSV, inscrit au journal ; contrôle de la période.
        $csv = $this->get('/api/backoffice/accounting?format=csv', $finance)->assertOk();
        $this->assertStringContainsString('TOTAL', $csv->getContent());
        $this->assertTrue(StaffAuditLog::where('action', 'accounting.exported')->exists());
        $this->getJson('/api/backoffice/accounting?from=2024-01-01&to=2026-01-01', $finance)->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        // Ni le support, ni une officine (même titulaire) n'y ont accès.
        $this->getJson('/api/backoffice/accounting', $this->platformHeaders('support'))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/backoffice/accounting', $owner)->assertForbidden();
    }

    public function test_comptabilite_propre_de_muzaya_abonnements_depenses_syscohada(): void
    {
        [$shop] = $this->pharmacy();
        $plan = \App\Models\SubscriptionPlan::create(['name' => 'Essentiel', 'price' => 25000, 'duration_months' => 1, 'features' => [], 'active' => true]);
        $sub = \App\Models\Subscription::create(['shop_id' => $shop->id, 'plan_id' => $plan->id, 'status' => 'active', 'started_at' => now()->subDays(20)->toDateString(), 'ends_at' => now()->addDays(10)->toDateString()]);
        $pay = fn ($amount, $method, $extra = []) => \App\Models\SubscriptionPayment::create($extra + ['subscription_id' => $sub->id, 'amount' => $amount, 'method' => $method, 'reference' => 'R' . uniqid(), 'period_start' => now()->toDateString(), 'period_end' => now()->addMonth()->toDateString(), 'recorded_by' => 'MUZAYA', 'paid_at' => now()]);
        $pay(25000, 'mtn_momo');
        $pay(25000, 'especes');
        $pay(99000, 'mtn_momo', ['rejected_at' => now(), 'rejection_reason' => 'Faux']); // refusé : hors recettes

        $finance = $this->platformHeaders('finance');
        $base = '/api/backoffice/accounting/muzaya';
        $set = $this->getJson("{$base}/settings", $finance)->assertOk();
        $this->assertContains('Hébergement et services informatiques', collect($set->json('categories'))->pluck('name'));
        $this->assertSame('552', collect($set->json('accounts'))->firstWhere('method_key', 'mtn')['code']);
        $host = collect($set->json('categories'))->firstWhere('name', 'Hébergement et services informatiques');
        $this->assertSame('634', $host['code']);
        $bank = collect($set->json('accounts'))->firstWhere('method_key', 'card')['id'];

        $this->postJson("{$base}/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $host['id'], 'accounting_account_id' => $bank, 'label' => 'Serveur OVH', 'amount' => 8000], $finance)->assertCreated();
        // Une catégorie d'une officine est refusée dans la comptabilité MUZAYA (et inversement).
        $owner = $this->staff($shop->id, 'titulaire');
        [$rent, $shopCash] = $this->ids("/api/backoffice/officine/{$shop->id}/accounting", $owner);
        $this->app['auth']->forgetGuards();
        $this->postJson("{$base}/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $rent, 'accounting_account_id' => $bank, 'label' => 'Loyer', 'amount' => 10], $finance)->assertUnprocessable()->assertJsonValidationErrors('expense_category_id');
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/backoffice/officine/{$shop->id}/accounting/expenses", ['date' => now()->toDateString(), 'expense_category_id' => $host['id'], 'accounting_account_id' => $shopCash, 'label' => 'X', 'amount' => 10], $owner)->assertUnprocessable();
        $this->getJson("/api/backoffice/officine/{$shop->id}/accounting/summary", $owner)->assertOk()->assertJsonPath('expenses', 0);

        $this->app['auth']->forgetGuards();
        $sum = $this->getJson("{$base}/summary", $finance)->assertOk()
            ->assertJsonPath('revenue', 50000)->assertJsonPath('expenses', 8000)->assertJsonPath('result', 42000)
            ->assertJsonPath('revenue_by_source.0.key', 'abonnement');
        $balances = collect($sum->json('treasury.accounts'))->pluck('balance', 'name');
        $this->assertSame([25000, 25000, -8000], [$balances['MTN Mobile Money'], $balances['Caisse (espèces)'], $balances['Banque']]);

        // Export SYSCOHADA : partie double équilibrée, 706 pour les abonnements, 634 / 521 pour la dépense.
        $csv = $this->get("{$base}/journal?format=syscohada", $finance)->assertOk()->getContent();
        $this->assertStringContainsString('"552";', $csv);
        $this->assertStringContainsString('"706";', $csv);
        $this->assertStringContainsString('"634";', $csv);
        $debit = $credit = 0;
        foreach (array_slice(explode("\r\n", trim($csv)), 1) as $line) {
            $c = str_getcsv($line, ';');
            $debit += (int) $c[5];
            $credit += (int) $c[6];
        }
        $this->assertSame([58000, 58000], [$debit, $credit]);
        $this->get("{$base}/result.pdf", $finance)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertTrue(StaffAuditLog::where('action', 'expense.recorded')->exists());

        // N° de compte modifiable, contrôlé.
        $this->patchJson("{$base}/categories/{$host['id']}", ['code' => 'abc'], $finance)->assertUnprocessable();
        $this->patchJson("{$base}/categories/{$host['id']}", ['code' => '6345'], $finance)->assertOk();

        // Échéances à encaisser.
        $this->getJson('/api/backoffice/accounting/receivables', $finance)->assertOk()->assertJsonPath('upcoming.count', 1)->assertJsonPath('upcoming.amount', 25000);

        // Administrateur général : consultation seule ; support : rien.
        $admin = $this->platformHeaders('admin_general');
        $this->getJson("{$base}/summary", $admin)->assertOk();
        $this->postJson("{$base}/expenses", [], $admin)->assertForbidden();
        $this->patchJson("{$base}/settings", ['reference_required_above' => 5], $admin)->assertForbidden();
        $this->getJson("{$base}/summary", $this->platformHeaders('support'))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson("{$base}/summary", $owner)->assertForbidden();
    }

    public function test_comptabilite_depuis_l_espace_pharmacie_du_site_et_verrouillage(): void
    {
        [$shop, $p] = $this->pharmacy();
        $seller = $shop->user;
        $h = $this->pharmaHeaders();
        $this->actingAs($seller, 'sanctum');

        $this->postJson('/api/shop/cash/open', ['opening_float' => 0], $h)->assertCreated();
        $this->postJson('/api/shop/cash/sales', ['items' => [['product_id' => $p->id, 'quantity' => 2]], 'payment_method' => 'cash'], $h)->assertCreated();
        $set = $this->getJson('/api/shop/accounting/settings', $h)->assertOk();
        $rent = collect($set->json('categories'))->firstWhere('name', 'Loyer')['id'];
        $cash = collect($set->json('accounts'))->firstWhere('method_key', 'cash')['id'];
        $old = now()->subDays(40)->toDateString();
        $e = $this->postJson('/api/shop/accounting/expenses', ['date' => $old, 'expense_category_id' => $rent, 'accounting_account_id' => $cash, 'label' => 'Loyer', 'amount' => 1000], $h)->assertCreated()->json('expense.id');
        $this->getJson('/api/shop/accounting/summary?from=' . $old, $h)->assertOk()->assertJsonPath('revenue', 3000)->assertJsonPath('expenses', 1000);
        $this->get('/api/shop/accounting/journal?format=syscohada', $h)->assertOk();

        // Verrouiller le mois vérifié : plus de saisie ni d'annulation à cette date.
        $lock = now()->subDays(30)->toDateString();
        $this->patchJson('/api/shop/accounting/settings', ['locked_until' => $lock], $h)->assertOk();
        $this->postJson('/api/shop/accounting/expenses', ['date' => $old, 'expense_category_id' => $rent, 'accounting_account_id' => $cash, 'label' => 'Oubli', 'amount' => 10], $h)->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->postJson("/api/shop/accounting/expenses/{$e}/cancel", ['reason' => 'Erreur'], $h)->assertUnprocessable();
        // Rouvrir exige un motif.
        $this->patchJson('/api/shop/accounting/settings', ['locked_until' => null], $h)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson('/api/shop/accounting/settings', ['locked_until' => null, 'reason' => 'Facture oubliée'], $h)->assertOk();
        $this->postJson("/api/shop/accounting/expenses/{$e}/cancel", ['reason' => 'Erreur'], $h)->assertOk();

        // Un autre pharmacien ne voit ni ne touche cette comptabilité ; un client n'en a pas.
        $other = $this->seller();
        $this->actingAs($other, 'sanctum');
        $this->getJson('/api/shop/accounting/summary', $h)->assertOk()->assertJsonPath('revenue', 0);
        $this->postJson("/api/shop/accounting/expenses/{$e}/cancel", ['reason' => 'Tentative'], $h)->assertNotFound();
        $this->postJson('/api/shop/accounting/expenses', ['date' => now()->toDateString(), 'expense_category_id' => $rent, 'accounting_account_id' => $cash, 'label' => 'Vol', 'amount' => 10], $h)->assertUnprocessable();
        $this->actingAs($this->client(), 'sanctum');
        $this->getJson('/api/shop/accounting/summary', $h)->assertNotFound();
    }
}
