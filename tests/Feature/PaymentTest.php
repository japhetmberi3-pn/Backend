<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Paiement Mobile Money en ligne : faux fournisseur, suivi, expiration, notifications signées. */
class PaymentTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        config(['payments.driver' => 'fake', 'payments.webhook_secret' => 'secret-de-test']);
        PaymentMethod::where('code', 'mobile_money')->update(['enabled' => true]);
    }

    private function order(User $client, string $method = 'mobile_money'): int
    {
        $product = $this->productOf($this->seller(), ['price' => 2500, 'stock' => 10]);
        $this->app['auth']->forgetGuards();

        return $this->actingAs($client, 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => $method,
            'items' => [['product_id' => $product->id, 'quantity' => 2]]], $this->pharmaHeaders())->assertCreated()->json('order.id');
    }

    private function as(User $u, string $method, string $path, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum')->json($method, '/api' . $path, $data, $this->pharmaHeaders());
    }

    public function test_paiement_valide_sur_le_telephone(): void
    {
        $client = $this->client();
        $id = $this->order($client);

        $this->as($this->client(), 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertNotFound();
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'orange', 'phone' => '06 123 45 67'])->assertUnprocessable();
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '+33 6 12 34 56 78'])->assertUnprocessable();
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertCreated()
            ->assertJsonPath('payment.status', 'pending')->assertJsonPath('payment.amount', 5000)->assertJsonPath('payment.phone', '+242 06 123 45 67');
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertUnprocessable(); // déjà en cours

        // Rien ne se valide tout seul : ni avec le temps, ni par la pharmacie.
        $this->travel(2)->minutes();
        $this->as($client, 'GET', "/orders/{$id}/payment")->assertOk()->assertJsonPath('payment.status', 'pending')->assertJsonPath('order.payment_status', 'pending')->assertJsonPath('test', true);
        $seller = User::find(Order::find($id)->items()->first()->product->user_id);
        $this->assertSame(0, $seller->notifications()->count(), 'pharmacie prévenue seulement après paiement');
        $this->as($seller, 'PATCH', "/orders/{$id}/status", ['status' => 'confirmed'])->assertUnprocessable()->assertJsonPath('message', 'Paiement Mobile Money pas encore reçu : la commande ne peut pas être confirmée.');
        $this->assertSame('pending', Order::find($id)->status);

        // Le client valide sur son téléphone (simulé en mode test).
        $this->as($this->client(), 'POST', "/orders/{$id}/payment/simulate", ['accepted' => true])->assertNotFound();
        $this->as($client, 'POST', "/orders/{$id}/payment/simulate", ['accepted' => true])->assertOk()->assertJsonPath('payment.status', 'success');
        $this->as($client, 'GET', "/orders/{$id}/payment")->assertJsonPath('order.payment_status', 'paid');
        $this->assertGreaterThan(0, $seller->notifications()->count());
        $this->as($seller, 'PATCH', "/orders/{$id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertNotNull(Order::find($id)->paid_at);
        $this->assertSame(1, $client->notifications()->where('data->type', 'order_paid')->count());
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertUnprocessable()->assertJsonPath('message', 'Cette commande est déjà payée.');
    }

    public function test_refus_puis_expiration_puis_nouvel_essai(): void
    {
        $client = $this->client();
        $id = $this->order($client);
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'airtel', 'phone' => '05 550 00 00'])->assertCreated();
        $this->as($client, 'GET', "/orders/{$id}/payment")->assertJsonPath('payment.status', 'failed')->assertJsonPath('payment.failure_reason', 'Solde insuffisant.')->assertJsonPath('order.payment_status', 'pending');

        // Pas validé à temps : expiré par la tâche planifiée, même sans visite du client.
        config(['payments.driver' => 'none']);
        Payment::query()->delete();
        config(['payments.driver' => 'fake']);
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertCreated();
        Payment::query()->update(['created_at' => now()->subMinutes(11)]);
        $this->artisan('payments:expire')->assertSuccessful();
        $this->assertSame('expired', Payment::sole()->status);
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertCreated();
    }

    public function test_commande_jamais_payee_annulee_et_stock_rendu(): void
    {
        $client = $this->client();
        $id = $this->order($client);
        $product = Order::find($id)->items()->first()->product;
        $this->assertSame(8, $product->fresh()->stock);

        $this->artisan('payments:expire')->assertSuccessful();
        $this->assertSame('pending', Order::find($id)->status, 'délai pas encore dépassé');

        Order::whereKey($id)->update(['created_at' => now()->subMinutes(31)]);
        $this->artisan('payments:expire')->assertSuccessful();
        $this->assertSame('cancelled', Order::find($id)->status);
        $this->assertSame(10, $product->fresh()->stock);
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertUnprocessable();
    }

    public function test_montant_different_refuse(): void
    {
        $client = $this->client();
        $id = $this->order($client);
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertCreated();
        $body = json_encode(['reference' => Payment::sole()->reference, 'status' => 'success', 'amount' => 100]);
        $this->call('POST', '/api/payments/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_APP' => 'pharmaconnect', 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $body, 'secret-de-test')], $body)->assertOk();
        $this->assertSame(['failed', 'pending'], [Payment::sole()->status, Order::find($id)->payment_status]);
    }

    public function test_notification_du_fournisseur_signee(): void
    {
        $client = $this->client();
        $id = $this->order($client);
        $this->as($client, 'POST', "/orders/{$id}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertCreated();
        $ref = Payment::sole()->reference;
        $body = json_encode(['reference' => $ref, 'status' => 'success']);
        $send = fn (string $sig) => $this->call('POST', '/api/payments/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_APP' => 'pharmaconnect', 'HTTP_X_SIGNATURE' => $sig], $body);

        $send('fausse')->assertUnauthorized();
        $this->assertSame('pending', Order::find($id)->payment_status);
        $send(hash_hmac('sha256', $body, 'secret-de-test'))->assertOk()->assertJsonPath('used', true);
        $send(hash_hmac('sha256', $body, 'secret-de-test'))->assertOk(); // renvoyée : sans effet
        $this->assertSame('paid', Order::find($id)->payment_status);
        $this->assertSame(1, $client->notifications()->where('data->type', 'order_paid')->count());

        // Une notification « échec » tardive ne défait pas un paiement réussi.
        $late = json_encode(['reference' => $ref, 'status' => 'failed']);
        $this->call('POST', '/api/payments/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_APP' => 'pharmaconnect', 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $late, 'secret-de-test')], $late)->assertOk();
        $this->assertSame(['success', 'paid'], [Payment::sole()->status, Order::find($id)->payment_status]);
    }

    public function test_sans_fournisseur_mobile_money_reste_a_venir(): void
    {
        config(['payments.driver' => 'none']);
        $client = $this->client();
        $this->as($client, 'GET', '/payment-methods?all=1')->assertOk()->assertJsonFragment(['code' => 'mobile_money', 'coming_soon' => true]);
        $client = $this->client();
        $product = $this->productOf($this->seller());
        $this->as($client, 'POST', '/orders', ['order_type' => 'purchase', 'payment_method' => 'mobile_money', 'items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertUnprocessable();
        $cash = $this->order($client, 'cash_on_delivery');
        $this->as($client, 'POST', "/orders/{$cash}/pay", ['operator' => 'mtn', 'phone' => '06 123 45 67'])->assertUnprocessable();

        config(['payments.driver' => 'fake']);
        $this->as($client, 'GET', '/payment-methods?all=1')->assertJsonFragment(['code' => 'mobile_money', 'coming_soon' => false, 'enabled' => true]);
    }
}
