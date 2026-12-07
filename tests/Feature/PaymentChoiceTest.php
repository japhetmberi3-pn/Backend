<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Support\AppContext;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Module « Choisir un mode de paiement » de PharmaConnect :
 * paiement à la livraison disponible, MTN MoMo / Airtel Money « À venir ».
 */
class PaymentChoiceTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        // Les données de ces tests vivent dans la base PharmaConnect.
        AppContext::use(AppContext::PHARMA);
    }

    private function order(array $extra = [])
    {
        $client = $this->client();
        $product = $this->productOf($this->seller());

        return $this->actingAs($client, 'sanctum')->postJson('/api/orders', $extra + [
            'order_type' => 'purchase',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $this->pharmaHeaders());
    }

    public function test_pharmaconnect_affiche_le_paiement_a_la_livraison_et_mobile_money_a_venir(): void
    {
        $methods = $this->actingAs($this->client(), 'sanctum')
            ->getJson('/api/payment-methods?all=1', $this->pharmaHeaders())
            ->assertOk()
            ->json();

        $this->assertSame(['cash_on_delivery', 'mobile_money'], array_column($methods, 'code'));
        $this->assertTrue($methods[0]['enabled']);
        $this->assertFalse($methods[0]['coming_soon']);
        $this->assertSame('Payez lorsque votre commande vous est remise.', $methods[0]['description']);
        $this->assertSame('MTN MoMo / Airtel Money', $methods[1]['name']);
        $this->assertFalse($methods[1]['enabled']);
        $this->assertTrue($methods[1]['coming_soon']);
    }

    public function test_sans_all_la_liste_reste_celle_d_avant_pour_shopx(): void
    {
        $this->actingAs($this->client(), 'sanctum')
            ->getJson('/api/payment-methods', $this->pharmaHeaders())
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.code', 'cash_on_delivery')
            ->assertJsonMissingPath('0.coming_soon');
    }

    public function test_la_commande_enregistre_le_mode_choisi(): void
    {
        $id = $this->order(['payment_method' => 'cash_on_delivery'])->assertCreated()->json('order.id');

        $this->assertDatabaseHas('orders', ['id' => $id, 'payment_method' => 'cash_on_delivery', 'payment_status' => 'pending'], 'pharma');
    }

    public function test_un_mode_a_venir_ne_peut_pas_etre_force_dans_une_commande(): void
    {
        $this->order(['payment_method' => 'mobile_money'])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->order(['payment_method' => 'bitcoin'])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
    }

    public function test_l_admin_ne_peut_pas_activer_un_mode_a_venir(): void
    {
        $mobile = PaymentMethod::where('code', 'mobile_money')->firstOrFail();

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/admin/payment-methods/{$mobile->id}", ['enabled' => true], $this->pharmaHeaders())
            ->assertUnprocessable();

        $this->assertFalse($mobile->fresh()->enabled);
    }

    public function test_le_statut_a_venir_ne_se_modifie_pas_par_l_api(): void
    {
        $mobile = PaymentMethod::where('code', 'mobile_money')->firstOrFail();

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/admin/payment-methods/{$mobile->id}", ['coming_soon' => false, 'name' => 'Mobile Money'], $this->pharmaHeaders())
            ->assertOk();

        $this->assertTrue($mobile->fresh()->coming_soon);
    }
}
