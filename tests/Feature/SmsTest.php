<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Settings;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** SMS aux clients : commande disponible, en route, annulée, paiement confirmé ; jamais en double. */
class SmsTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        config(['sms.driver' => 'log']);
    }

    private function order(User $client, User $seller, array $extra = []): int
    {
        $product = $this->productOf($seller, ['stock' => 10]);
        $this->app['auth']->forgetGuards();

        return $this->actingAs($client, 'sanctum')->postJson('/api/orders', $extra + ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery',
            'items' => [['product_id' => $product->id, 'quantity' => 1]]], $this->pharmaHeaders())->assertCreated()->json('order.id');
    }

    private function setStatus(User $seller, int $id, string $status)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($seller, 'sanctum')->patchJson("/api/orders/{$id}/status", ['status' => $status], $this->pharmaHeaders())->assertOk();
    }

    public function test_retrait_puis_livraison_puis_annulation(): void
    {
        $client = $this->client();
        $seller = $this->seller();
        $seller->shop->update(['name' => 'Pharmacie du Plateau']);

        $pickup = $this->order($client, $seller, ['phone' => '06 123 45 67']);
        foreach (['confirmed', 'preparing', 'shipped'] as $s) {
            $this->setStatus($seller, $pickup, $s);
        }
        $sms = SmsMessage::sole();
        $tracking = Order::find($pickup)->tracking_number;
        $this->assertSame(['242061234567', 'order_shipped', 'sent'], [$sms->to, $sms->event, $sms->status]);
        $this->assertSame("PharmaConnect : votre commande {$tracking} est disponible chez Pharmacie du Plateau. Présentez ce SMS au comptoir.", $sms->body);

        // Livraison (ouverte par les services de livraison, réglés ailleurs) : on transforme la commande.
        $delivery = $this->order($client, $seller, ['phone' => '05 555 12 34']);
        Order::whereKey($delivery)->update(['order_type' => 'delivery', 'delivery_code' => '4821']);
        Order::whereKey($delivery)->update(['status' => 'shipped']); // sans événement
        Order::find($delivery)->update(['status' => 'preparing']);
        Order::find($delivery)->update(['status' => 'shipped']);
        $code = Order::find($delivery)->delivery_code;
        $this->assertStringEndsWith("est en route. Code à donner au livreur : {$code}.", SmsMessage::where('order_id', $delivery)->sole()->body);

        // Annulée, puis rétablie et annulée à nouveau : un seul SMS d'annulation.
        $this->setStatus($seller, $delivery, 'cancelled');
        Order::find($delivery)->update(['status' => 'preparing']);
        Order::find($delivery)->update(['status' => 'cancelled']);
        $this->assertSame(1, SmsMessage::where('order_id', $delivery)->where('event', 'order_cancelled')->count());
    }

    public function test_sans_numero_sans_fournisseur_ou_desactive_rien_ne_part(): void
    {
        $client = $this->client();
        $seller = $this->seller();
        $noPhone = $this->order($client, $seller);
        Order::find($noPhone)->update(['status' => 'shipped']);

        $id = $this->order($client, $seller, ['phone' => '06 123 45 67']);
        config(['sms.driver' => 'none']);
        Order::find($id)->update(['status' => 'cancelled']);
        config(['sms.driver' => 'log']);
        Settings::put(['sms_enabled' => false]);
        Order::find($this->order($client, $seller, ['phone' => '06 123 45 67']))->update(['status' => 'cancelled']);
        $this->assertSame(0, SmsMessage::count());
    }

    public function test_paiement_mobile_money_confirme_par_sms_au_numero_debite(): void
    {
        config(['payments.driver' => 'fake']);
        PaymentMethod::where('code', 'mobile_money')->update(['enabled' => true]);
        $client = $this->client();
        $id = $this->order($client, $this->seller(), ['payment_method' => 'mobile_money']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum')->postJson("/api/orders/{$id}/pay", ['operator' => 'airtel', 'phone' => '05 444 33 22'], $this->pharmaHeaders())->assertCreated();
        $this->actingAs($client, 'sanctum')->postJson("/api/orders/{$id}/payment/simulate", ['accepted' => true], $this->pharmaHeaders())->assertOk();
        $this->actingAs($client, 'sanctum')->getJson("/api/orders/{$id}/payment", $this->pharmaHeaders())->assertJsonPath('order.payment_status', 'paid');
        $sms = SmsMessage::sole();
        $this->assertSame(['242054443322', 'paid'], [$sms->to, $sms->event]);
        $this->assertStringContainsString('FCFA confirmé pour la commande', $sms->body);
    }
}
