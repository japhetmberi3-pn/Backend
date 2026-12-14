<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\ProductBatch;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Module « Stocks » de l'équipe PharmaConnect : état du stock de toutes les pharmacies. */
class StockOverviewTest extends PharmaTestCase
{
    use CreatesShopData;

    private function login(?string $role, ?int $shopId = null, ?string $shopRole = null): array
    {
        $this->app['auth']->forgetGuards();
        $s = StaffUser::create(['name' => 'A', 'email' => uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => $role ? Role::where('slug', $role)->value('id') : null, 'active' => true]);
        if ($shopId) {
            StaffPharmacy::create(['staff_user_id' => $s->id, 'shop_id' => $shopId, 'role_id' => Role::where('slug', $shopRole)->value('id'), 'active' => true]);
        }

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token'));
    }

    public function test_etat_des_stocks_de_toutes_les_pharmacies(): void
    {
        AppContext::use(AppContext::PHARMA);
        $sa = $this->seller();
        $sb = $this->seller();
        $this->productOf($sa, ['name' => 'Doliprane', 'stock' => 0]);
        $low = $this->productOf($sa, ['name' => 'Coartem', 'stock' => 2]);
        $this->productOf($sb, ['name' => 'Amoxicilline', 'stock' => 50]);
        ProductBatch::create(['shop_id' => $sa->shop->id, 'product_id' => $low->id, 'lot_number' => 'L1', 'expiry_date' => now()->addDays(10)->toDateString(), 'quantity' => 2, 'remaining' => 2]);

        $h = $this->login('admin_general');
        $r = $this->getJson('/api/backoffice/stock', $h)->assertOk();
        $r->assertJsonPath('totals.out', 1)->assertJsonPath('totals.low', 1)->assertJsonPath('totals.expiring', 1);
        $a = collect($r->json('pharmacies'))->firstWhere('id', $sa->shop->id);
        $this->assertSame([2, 1, 1, 1], [$a['products'], $a['out'], $a['low'], $a['expiring']]);
        $this->assertCount(3, $r->json('alerts'));

        $this->assertSame(['Doliprane'], array_column(array_column($this->getJson('/api/backoffice/stock?alert=out', $h)->json('alerts'), 'product'), 'name'));
        $this->assertCount(0, $this->getJson("/api/backoffice/stock?shop_id={$sb->shop->id}", $h)->json('alerts'));

        // L'administrateur gère le stock de n'importe quelle pharmacie : réapprovisionner, corriger, retirer un lot.
        $r->assertJsonPath('can_manage', true);
        $base = "/api/backoffice/officine/{$sa->shop->id}";
        $this->postJson("{$base}/stock/movements", ['type' => 'entree', 'product_id' => $low->id, 'quantity' => 40, 'lot_number' => 'NEW-1', 'expiry_date' => now()->addYear()->toDateString(), 'supplier' => 'Laborex'], $h)->assertCreated()->assertJsonPath('stock', 42);
        $lot = collect($this->getJson('/api/backoffice/stock?alert=expiring', $h)->json('alerts'))->first();
        $this->postJson("{$base}/stock/batches/{$lot['batch_id']}/withdraw", ['note' => 'Lot rappelé'], $h)->assertOk();
        $this->postJson("{$base}/stock/movements", ['type' => 'inventaire', 'product_id' => $low->id, 'quantity' => 40, 'note' => 'Comptage'], $h)->assertCreated()->assertJsonPath('stock', 40);
        $this->getJson('/api/backoffice/stock', $h)->assertJsonPath('totals.low', 0)->assertJsonPath('totals.expiring', 0);

        // … et inscrit un nouveau médicament dans une pharmacie, avec son stock de départ.
        $pid = $this->postJson("{$base}/products", ['name' => 'Efferalgan', 'price' => 1800, 'dci' => 'Paracétamol', 'dosage' => '500 mg', 'form' => 'Comprimé effervescent', 'laboratory' => 'UPSA'], $h)->assertCreated()->assertJsonPath('product.archived_at', null)->json('product.id');
        $this->postJson("{$base}/stock/movements", ['type' => 'entree', 'product_id' => $pid, 'quantity' => 24, 'lot_number' => 'EF1', 'expiry_date' => now()->addYear()->toDateString()], $h)->assertCreated()->assertJsonPath('stock', 24);

        // Sans la permission « stock.manage » : consultation seulement.
        $hs = $this->login('support');
        if (\App\Models\Backoffice\StaffUser::latest('id')->first()->hasPermission('pharmacies.view')) {
            $this->getJson('/api/backoffice/stock', $hs)->assertOk()->assertJsonPath('can_manage', false);
            $this->postJson("{$base}/stock/movements", ['type' => 'inventaire', 'product_id' => $low->id, 'quantity' => 1, 'note' => 'x'], $hs)->assertForbidden();
        }

        // Un employé d'officine n'a pas accès à la vue de toutes les pharmacies.
        $this->getJson('/api/backoffice/stock', $this->login(null, $sa->shop->id, 'titulaire'))->assertForbidden();
    }
}
