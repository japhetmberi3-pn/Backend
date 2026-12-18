<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Codes promo : gestion au back-office, essai au panier, remise sur la commande et le paiement. */
class PromoCodeTest extends PharmaTestCase
{
    use CreatesShopData;

    private function staff(string $role): array
    {
        AppContext::use(AppContext::BACKOFFICE);
        $this->app['auth']->forgetGuards();
        $staff = StaffUser::create(['name' => $role, 'email' => $role . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    private function orderWith(User $client, int $productId, ?string $code, int $qty = 2)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($client, 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'promo_code' => $code,
            'items' => [['product_id' => $productId, 'quantity' => $qty]]], $this->pharmaHeaders());
    }

    public function test_back_office_cree_et_le_client_profite_de_la_remise(): void
    {
        $h = $this->staff('admin_general');
        $this->postJson('/api/backoffice/promo-codes', ['code' => 'bienvenue 10', 'type' => 'percent', 'value' => 150], $h)->assertStatus(422)->assertJsonValidationErrors('value');
        $this->postJson('/api/backoffice/promo-codes', ['code' => 'bienvenue10', 'type' => 'percent', 'value' => 10, 'max_discount' => 1500, 'min_amount' => 2000], $h)
            ->assertCreated()->assertJsonPath('code.code', 'BIENVENUE10');
        $this->assertSame(403, $this->getJson('/api/backoffice/promo-codes', $this->staff('caissier'))->status());

        AppContext::use(AppContext::PHARMA);
        $client = $this->client();
        $product = $this->productOf($this->seller(), ['stock' => 50, 'price' => 6000]);

        // Essai au panier.
        $this->actingAs($client, 'sanctum')->postJson('/api/promo-codes/check', ['promo_code' => 'bienvenue10', 'items' => [['product_id' => $product->id, 'quantity' => 1]]], $this->pharmaHeaders())
            ->assertOk()->assertJsonPath('discount', 600);
        $this->actingAs($client, 'sanctum')->postJson('/api/promo-codes/check', ['promo_code' => 'NOPE', 'items' => [['product_id' => $product->id, 'quantity' => 1]]], $this->pharmaHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('promo_code');

        // 10 % de 18 000 = 1 800, plafonné à 1 500 ; utilisation unique par client.
        $id = $this->orderWith($client, $product->id, 'Bienvenue10', 3)->assertCreated()->json('order.id');
        $order = Order::find($id);
        $this->assertSame(['BIENVENUE10', 1500.0], [$order->promo_code, (float) $order->discount]);
        $this->assertSame(16500.0, \App\Services\Payments\MobileMoney::amount($order));
        $this->orderWith($client, $product->id, 'BIENVENUE10')->assertStatus(422)->assertJsonValidationErrors('promo_code');
        $this->assertSame(1, Order::count(), 'commande refusée : rien n’est enregistré');

        // Annuler la commande rend l'utilisation.
        Order::whereKey($id)->update(['status' => 'cancelled']);
        $this->orderWith($client, $product->id, 'BIENVENUE10')->assertCreated();

        AppContext::use(AppContext::BACKOFFICE);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/backoffice/promo-codes', $h)->assertOk()->assertJsonPath('codes.0.uses', 1)->assertJsonPath('codes.0.discounts', 1200);
        $promo = PromoCode::sole();
        $this->deleteJson("/api/backoffice/promo-codes/{$promo->id}", [], $h)->assertOk();
        $this->assertFalse($promo->fresh()->active, 'déjà utilisé : suspendu, pas supprimé');
    }

    public function test_regles_minimum_pharmacie_et_dates(): void
    {
        AppContext::use(AppContext::PHARMA);
        $client = $this->client();
        $seller = $this->seller();
        $other = $this->seller();
        $product = $this->productOf($seller, ['stock' => 50, 'price' => 1000]);
        PromoCode::create(['code' => 'MINI', 'type' => 'fixed', 'value' => 500, 'min_amount' => 5000]);
        PromoCode::create(['code' => 'AILLEURS', 'type' => 'fixed', 'value' => 500, 'shop_id' => $other->shop->id]);
        PromoCode::create(['code' => 'BIENTOT', 'type' => 'fixed', 'value' => 500, 'starts_at' => now()->addDay()]);
        PromoCode::create(['code' => 'FINI', 'type' => 'fixed', 'value' => 500, 'ends_at' => now()->subMinute()]);
        PromoCode::create(['code' => 'GROS', 'type' => 'fixed', 'value' => 99999, 'per_user' => 0]);

        foreach (['MINI' => 'au moins 5 000', 'AILLEURS' => 'uniquement chez', 'BIENTOT' => 'à partir du', 'FINI' => 'plus valable'] as $code => $msg) {
            $this->assertStringContainsString($msg, $this->orderWith($client, $product->id, $code)->assertStatus(422)->json('errors.promo_code.0'));
        }
        // La remise ne dépasse jamais le montant des articles ; per_user 0 = illimité.
        $id = $this->orderWith($client, $product->id, 'GROS')->assertCreated()->json('order.id');
        $this->assertSame(2000.0, (float) Order::find($id)->discount);
        $this->orderWith($client, $product->id, 'GROS')->assertCreated();
    }
}
