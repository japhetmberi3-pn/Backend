<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use App\Models\Order;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Module « Livraisons » : du colis à organiser jusqu'à la remise au client avec son code. */
class DeliveriesTest extends PharmaTestCase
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

    private function deliveryOrder($client, $product): Order
    {
        $this->app['auth']->forgetGuards();
        $id = $this->actingAs($client, 'sanctum')->postJson('/api/orders', [
            'order_type' => 'delivery',
            'recipient_name' => 'Jean Client',
            'phone' => '061234567',
            'city' => 'Brazzaville',
            'neighborhood' => 'Moungali',
            'address' => '12 rue Mbaka',
            'delivery_date' => now()->addDay()->toDateString(),
            'delivery_time' => '10:00',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $this->pharmaHeaders())->assertCreated()->json('id') ?? $this->lastOrderId();

        return Order::findOrFail($id);
    }

    private function lastOrderId(): int
    {
        return (int) Order::max('id');
    }

    public function test_parcours_complet_d_une_livraison(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $product = $this->productOf($seller, ['stock' => 10]);
        $client = $this->client();
        $order = $this->deliveryOrder($client, $product);

        $this->assertSame('to_assign', $order->delivery_status);
        $this->assertMatchesRegularExpression('/^\d{4}$/', (string) $order->delivery_code);

        $h = $this->login('admin_general');
        $this->getJson('/api/backoffice/deliveries?tab=todo', $h)->assertOk()
            ->assertJsonPath('counts.to_assign', 1)
            ->assertJsonMissingPath('data.0.delivery_code');

        $courier = $this->postJson('/api/backoffice/couriers', ['name' => 'Patrick', 'phone' => '055000000', 'vehicle' => 'moto'], $h)->assertCreated()->json('courier.id');
        $this->postJson("/api/backoffice/deliveries/{$order->id}/assign", ['courier_id' => $courier], $h)->assertOk();

        // La pharmacie n'a pas encore confirmé : le livreur ne peut pas partir.
        $this->postJson("/api/backoffice/deliveries/{$order->id}/depart", [], $h)->assertStatus(422);
        Order::whereKey($order->id)->update(['status' => 'confirmed']);
        $this->postJson("/api/backoffice/deliveries/{$order->id}/depart", [], $h)->assertOk();

        $wrong = $order->delivery_code === '0000' ? '1111' : '0000';
        $this->postJson("/api/backoffice/deliveries/{$order->id}/deliver", ['code' => $wrong], $h)->assertStatus(422);
        $this->postJson("/api/backoffice/deliveries/{$order->id}/deliver", ['code' => $order->delivery_code], $h)->assertOk();

        $order->refresh();
        $this->assertSame('delivered', $order->delivery_status);
        $this->assertSame('delivered', $order->status);
        $this->assertNotNull($order->delivered_at);
        $this->assertTrue($client->notifications()->where('data->type', 'delivery')->exists());

        // Le client voit son code et son livreur ; personne d'autre.
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum')->getJson("/api/orders/{$order->id}", $this->pharmaHeaders())->assertOk()
            ->assertJsonPath('delivery_code', $order->delivery_code)
            ->assertJsonPath('courier.name', 'Patrick');
    }

    public function test_livraison_manquee_et_cloisonnement_des_officines(): void
    {
        AppContext::use(AppContext::PHARMA);
        $sa = $this->seller();
        $sb = $this->seller();
        $orderA = $this->deliveryOrder($this->client(), $this->productOf($sa, ['stock' => 5]));
        $orderB = $this->deliveryOrder($this->client(), $this->productOf($sb, ['stock' => 5]));

        $h = $this->login(null, $sa->shop->id, 'titulaire');
        $base = "/api/backoffice/officine/{$sa->shop->id}";
        $this->getJson("{$base}/deliveries?tab=all", $h)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("{$base}/deliveries/{$orderB->id}/fail", ['reason' => 'x'], $h)->assertNotFound();

        $courier = $this->postJson("{$base}/couriers", ['name' => 'Moïse', 'phone' => '066000000', 'vehicle' => 'pied'], $h)->assertCreated()->json('courier.id');
        $this->postJson("{$base}/deliveries/{$orderA->id}/assign", ['courier_id' => $courier], $h)->assertOk();
        $this->postJson("{$base}/deliveries/{$orderA->id}/fail", ['reason' => 'Client absent'], $h)->assertOk();

        $orderA->refresh();
        $this->assertSame('failed', $orderA->delivery_status);
        $this->assertSame(1, (int) $orderA->delivery_attempts);

        // Un comptable (sans gestion des commandes) ne peut pas organiser la livraison.
        $c = $this->login(null, $sa->shop->id, 'comptable');
        $this->postJson("{$base}/deliveries/{$orderA->id}/assign", ['courier_id' => $courier], $c)->assertForbidden();
    }

    public function test_gestion_des_transporteurs_et_remise_des_especes(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $order = $this->deliveryOrder($this->client(), $this->productOf($seller, ['stock' => 5, 'price' => 3000]));

        $h = $this->login(null, $seller->shop->id, 'titulaire');
        $base = "/api/backoffice/officine/{$seller->shop->id}";
        $id = $this->postJson("{$base}/couriers", [
            'kind' => 'company', 'name' => 'Rapide Express', 'contact_name' => 'M. Okemba', 'phone' => '066000000',
            'vehicle' => 'tricycle', 'plate_number' => 'BZ-1234', 'fee_per_delivery' => 700,
        ], $h)->assertCreated()->json('courier.id');

        // Un transporteur sans course se supprime ; on en recrée un pour la suite.
        $spare = $this->postJson("{$base}/couriers", ['name' => 'Temp', 'phone' => '061111111'], $h)->assertCreated()->json('courier.id');
        $this->deleteJson("{$base}/couriers/{$spare}", [], $h)->assertOk();

        $this->postJson("{$base}/deliveries/{$order->id}/assign", ['courier_id' => $id], $h)->assertOk();
        Order::whereKey($order->id)->update(['status' => 'confirmed']);
        $this->postJson("{$base}/deliveries/{$order->id}/depart", [], $h)->assertOk();
        $this->postJson("{$base}/deliveries/{$order->id}/deliver", ['code' => $order->delivery_code], $h)->assertOk();

        $row = collect($this->getJson("{$base}/couriers", $h)->assertOk()->json())->firstWhere('id', $id);
        $this->assertSame('company', $row['kind']);
        $this->assertSame(1, $row['delivered']);
        $this->assertSame(1, $row['cash_count']);
        $this->assertSame(3000 + (int) $order->delivery_fee, $row['cash_to_remit']);
        $this->assertSame(700, $row['due_month']);

        // Il a déjà livré : on ne peut plus le supprimer, seulement le désactiver.
        $this->deleteJson("{$base}/couriers/{$id}", [], $h)->assertStatus(422);
        $this->getJson("{$base}/couriers/{$id}", $h)->assertOk()->assertJsonCount(1, 'deliveries');

        $this->postJson("{$base}/couriers/{$id}/settle", [], $h)->assertOk()->assertJsonPath('total', 3000 + (int) $order->delivery_fee);
        $this->assertNotNull($order->fresh()->cash_remitted_at);
        $this->postJson("{$base}/couriers/{$id}/settle", [], $h)->assertStatus(422);
        $this->patchJson("{$base}/couriers/{$id}", ['active' => false], $h)->assertOk();
    }

    public function test_le_pharmacien_gere_ses_livraisons_depuis_le_site(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $other = $this->seller();
        $order = $this->deliveryOrder($this->client(), $this->productOf($seller, ['stock' => 5]));
        $foreign = $this->deliveryOrder($this->client(), $this->productOf($other, ['stock' => 5]));

        $this->app['auth']->forgetGuards();
        $this->actingAs($seller, 'sanctum');
        $h = $this->pharmaHeaders();
        $this->getJson('/api/shop/deliveries?tab=all', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order->id);
        $id = $this->postJson('/api/shop/couriers', ['name' => 'Jules', 'phone' => '064444444', 'vehicle' => 'moto'], $h)->assertCreated()->json('courier.id');
        $this->postJson("/api/shop/deliveries/{$order->id}/assign", ['courier_id' => $id], $h)->assertOk();
        $this->postJson("/api/shop/deliveries/{$foreign->id}/assign", ['courier_id' => $id], $h)->assertNotFound();

        // Un client n'a pas de pharmacie : refusé.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->client(), 'sanctum')->getJson('/api/shop/deliveries', $this->pharmaHeaders())->assertNotFound();
    }
}
