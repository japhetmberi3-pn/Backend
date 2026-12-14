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

    private function deliveryOrder($client, $product, array $extra = []): Order
    {
        // Un service de livraison configuré par PharmaConnect (aucun prix par défaut).
        if (!isset($extra['delivery_method_id']) && !\App\Models\DeliveryMethod::where('active', true)->exists()) {
            \App\Models\DeliveryMethod::create(['name' => 'Livraison standard', 'price' => 1000, 'active' => true, 'position' => 1]);
        }
        $this->app['auth']->forgetGuards();
        $id = $this->actingAs($client, 'sanctum')->postJson('/api/orders', $extra + [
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

    public function test_espace_livreur_lien_et_code_pin(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $client = $this->client();
        $order = $this->deliveryOrder($client, $this->productOf($seller, ['stock' => 5]));
        $other = $this->deliveryOrder($this->client(), $this->productOf($seller, ['stock' => 5]));

        $h = $this->login(null, $seller->shop->id, 'titulaire');
        $base = "/api/backoffice/officine/{$seller->shop->id}";
        $id = $this->postJson("{$base}/couriers", ['name' => 'Moïse', 'phone' => '066000000'], $h)->assertCreated()->json('courier.id');
        $access = $this->postJson("{$base}/couriers/{$id}/access", ['pin' => '2580'], $h)->assertOk()->json();
        $this->assertStringContainsString('/livreur?c=', $access['url']);
        $link = substr($access['url'], strpos($access['url'], '?c=') + 3);
        $this->assertDatabaseMissing('couriers', ['access_hash' => $link], 'pharma');
        $this->postJson("{$base}/deliveries/{$order->id}/assign", ['courier_id' => $id], $h)->assertOk();
        Order::whereKey($order->id)->update(['status' => 'confirmed']);

        $this->app['auth']->forgetGuards();
        $p = $this->pharmaHeaders();
        $this->postJson('/api/courier/login', ['link' => $link, 'pin' => '1111'], $p)->assertStatus(422);
        $token = $this->postJson('/api/courier/login', ['link' => $link, 'pin' => '2580'], $p)->assertOk()->json('token');
        $c = $p + ['X-Courier-Token' => $token];

        // Il ne voit que SES courses, sans le code du client.
        $me = $this->getJson('/api/courier/me', $c)->assertOk();
        $me->assertJsonCount(1, 'deliveries')->assertJsonPath('deliveries.0.id', $order->id)->assertJsonPath('deliveries.0.ready', true);
        $this->assertNull($me->json('deliveries.0.delivery_code'));
        $this->postJson("/api/courier/deliveries/{$other->id}/depart", [], $c)->assertNotFound();

        $this->postJson("/api/courier/deliveries/{$order->id}/depart", [], $c)->assertOk();
        $this->postJson("/api/courier/deliveries/{$order->id}/deliver", [], $c)->assertStatus(422);
        $this->postJson("/api/courier/deliveries/{$order->id}/deliver", ['code' => $order->delivery_code], $c)->assertOk();
        $this->assertSame('delivered', $order->fresh()->delivery_status);
        $this->assertDatabaseHas('staff_audit_logs', ['action' => 'delivery.delivered', 'actor_name' => 'Livreur : Moïse'], 'backoffice');

        // La pharmacie est prévenue : sur le site (pharmacien) et dans le back-office (titulaire).
        $this->assertTrue($seller->notifications()->where('data->type', 'delivery_update')->where('data->title', 'Commande livrée')->exists());
        $this->assertTrue($seller->notifications()->where('data->title', 'Livreur parti')->exists());
        $this->assertDatabaseHas('staff_notifications', ['title' => 'Commande livrée', 'type' => 'orders'], 'backoffice');

        // Bon de livraison : la pharmacie le récupère (back-office et site), une autre non.
        $this->app['auth']->forgetGuards();
        $this->getJson("{$base}/deliveries/{$order->id}", $h)->assertOk()->assertJsonPath('courier.name', 'Moïse')->assertJsonCount(1, 'items')->assertJsonMissingPath('delivery_code');
        $this->app['auth']->forgetGuards();
        $this->actingAs($seller, 'sanctum')->getJson("/api/shop/deliveries/{$order->id}", $p)->assertOk()->assertJsonPath('id', $order->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->seller(), 'sanctum')->getJson("/api/shop/deliveries/{$order->id}", $p)->assertNotFound();

        // La pharmacie coupe l'accès : la session du téléphone ne marche plus.
        $this->app['auth']->forgetGuards();
        $this->deleteJson("{$base}/couriers/{$id}/access", [], $h)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/courier/me', $c)->assertUnauthorized();
        $this->postJson('/api/courier/login', ['link' => $link, 'pin' => '2580'], $p)->assertNotFound();
    }

    public function test_espace_livreur_bloque_apres_cinq_erreurs(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $h = $this->login(null, $seller->shop->id, 'titulaire');
        $base = "/api/backoffice/officine/{$seller->shop->id}";
        $id = $this->postJson("{$base}/couriers", ['name' => 'Jules', 'phone' => '064444444'], $h)->assertCreated()->json('courier.id');
        $url = $this->postJson("{$base}/couriers/{$id}/access", [], $h)->assertOk()->json('url');
        $link = substr($url, strpos($url, '?c=') + 3);

        $this->app['auth']->forgetGuards();
        $p = $this->pharmaHeaders();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/courier/login', ['link' => $link, 'pin' => '000000'], $p)->assertStatus(422);
        }
        $this->postJson('/api/courier/login', ['link' => $link, 'pin' => '000000'], $p)->assertStatus(423);
        $this->getJson("{$base}/couriers", $h)->assertOk()->assertJsonPath('0.access_blocked', true);
    }

    public function test_services_de_livraison_choisis_par_le_client(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $product = $this->productOf($seller, ['stock' => 10]);
        $client = $this->client();
        \App\Models\DeliveryMethod::query()->delete();

        // PharmaConnect crée ses services (dont un partenaire), le client les voit.
        $h = $this->login('admin_general');
        $partner = $this->postJson('/api/backoffice/couriers', ['name' => 'Congo Express', 'kind' => 'company', 'phone' => '055111111', 'vehicle' => 'moto'], $h)->assertCreated()->json('courier.id');
        $std = $this->postJson('/api/backoffice/delivery-methods', ['name' => 'Standard', 'price' => 1000, 'delay_label' => 'Dans la journée'], $h)->assertCreated()->json('method.id');
        $exp = $this->postJson('/api/backoffice/delivery-methods', ['name' => 'Express', 'price' => 2500, 'delay_label' => 'En 1 heure', 'kind' => 'express', 'courier_id' => $partner], $h)->assertCreated()->json('method.id');
        $off = $this->postJson('/api/backoffice/delivery-methods', ['name' => 'Nuit', 'price' => 3000, 'active' => false], $h)->assertCreated()->json('method.id');

        // Logo : image acceptée, SVG refusé.
        $this->post("/api/backoffice/delivery-methods/{$exp}/logo", ['logo' => \Illuminate\Http\UploadedFile::fake()->image('logo.png', 120, 120)], $h)->assertOk();
        $this->post("/api/backoffice/delivery-methods/{$exp}/logo", ['logo' => \Illuminate\Http\UploadedFile::fake()->create('logo.svg', 2, 'image/svg+xml')], $h + ['Accept' => 'application/json'])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $list = $this->actingAs($client, 'sanctum')->getJson('/api/delivery-methods', $this->pharmaHeaders())->assertOk()->json();
        $this->assertSame(['Standard', 'Express'], array_column($list, 'name'));
        $this->assertSame('Congo Express', $list[1]['partner']);
        $this->assertNotNull($list[1]['logo_url']);
        $this->assertArrayNotHasKey('logo_path', $list[1]);

        // Le prix du service choisi devient les frais de livraison.
        $order = $this->deliveryOrder($client, $product, ['delivery_method_id' => $exp]);
        $this->assertSame(2500, (int) $order->delivery_fee);
        $this->assertSame('Express', $order->delivery_method_name);

        // Sans choix : le premier service ; un service désactivé est refusé.
        $this->assertSame('Standard', $this->deliveryOrder($client, $product)->delivery_method_name);
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum')->postJson('/api/orders', [
            'order_type' => 'delivery', 'delivery_method_id' => $off, 'recipient_name' => 'Jean', 'phone' => '061234567', 'city' => 'Brazzaville',
            'neighborhood' => 'Moungali', 'address' => '12 rue Mbaka', 'delivery_date' => now()->addDay()->toDateString(), 'delivery_time' => '10:00',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $this->pharmaHeaders())->assertStatus(422)->assertJsonValidationErrors('delivery_method_id');

        // Un service déjà utilisé ne se supprime pas ; un employé d'officine ne gère pas les services.
        $h = $this->login('admin_general');
        $this->deleteJson("/api/backoffice/delivery-methods/{$exp}", [], $h)->assertStatus(422);
        $this->deleteJson("/api/backoffice/delivery-methods/{$off}", [], $h)->assertOk();
        $this->patchJson("/api/backoffice/delivery-methods/{$std}", ['price' => 1500], $h)->assertOk()->assertJsonPath('method.price', 1500);
    }

    public function test_notifications_client_admins_et_agence_de_livraison(): void
    {
        AppContext::use(AppContext::PHARMA);
        $seller = $this->seller();
        $product = $this->productOf($seller, ['stock' => 10]);
        $client = $this->client();
        $super = $this->login('super_admin');
        $superId = StaffUser::latest('id')->value('id');
        $admin = $this->login('admin_general');
        $adminId = StaffUser::latest('id')->value('id');
        $finance = $this->login('finance');
        $financeId = StaffUser::latest('id')->value('id');

        // Nouvelle commande à livrer : le client et l'équipe qui organise les livraisons sont prévenus.
        $order = $this->deliveryOrder($client, $product);
        $this->assertTrue($client->notifications()->where('data->type', 'delivery')->where('data->status', 'to_assign')->exists());
        $staff = fn (int $id) => \App\Models\Backoffice\StaffNotification::where('staff_user_id', $id)->where('type', 'deliveries');
        $this->assertTrue($staff($superId)->where('title', 'Nouvelle livraison à organiser')->exists());
        $this->assertTrue($staff($adminId)->where('title', 'Nouvelle livraison à organiser')->exists());
        $this->assertFalse($staff($financeId)->exists()); // pas de permission « livraisons »

        // Agence de livraison abonnée aux alertes : elle reçoit la course sur son téléphone.
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response('', 201)]);
        [$public, $private] = \App\Services\WebPush::generateVapidKeys();
        config(['services.webpush.public_key' => $public, 'services.webpush.private_key' => $private, 'services.webpush.subject' => 'mailto:test@pc.test']);
        $this->app['auth']->forgetGuards();
        $agency = $this->postJson('/api/backoffice/couriers', ['name' => 'Congo Express', 'kind' => 'company', 'phone' => '055111111', 'vehicle' => 'moto'], $admin)->assertCreated()->json('courier.id');
        $ua = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($ua)['ec'];
        \App\Models\CourierPushSubscription::create(['courier_id' => $agency, 'endpoint' => 'https://push.example.test/abc', 'endpoint_hash' => hash('sha256', 'https://push.example.test/abc'),
            'p256dh' => rtrim(\App\Services\WebPush::b64e("\x04" . $d['x'] . $d['y']), '='), 'auth' => rtrim(\App\Services\WebPush::b64e(random_bytes(16)), '=')]);

        $this->postJson("/api/backoffice/deliveries/{$order->id}/assign", ['courier_id' => $agency], $admin)->assertOk();
        $this->assertTrue($client->notifications()->where('data->type', 'delivery')->where('data->status', 'assigned')->exists());
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->url() === 'https://push.example.test/abc');

        // Remise : le super admin est prévenu, pas l'admin qui a lui-même agi.
        Order::whereKey($order->id)->update(['status' => 'confirmed']);
        $this->postJson("/api/backoffice/deliveries/{$order->id}/depart", [], $admin)->assertOk();
        $this->postJson("/api/backoffice/deliveries/{$order->id}/deliver", ['code' => $order->fresh()->delivery_code], $admin)->assertOk();
        $this->assertTrue($staff($superId)->where('title', 'Livraison remise')->exists());
        $this->assertFalse($staff($adminId)->where('title', 'Livraison remise')->exists());
    }
}
