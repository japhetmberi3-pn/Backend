<?php

namespace Tests\Feature;

use App\Mail\OrderPlacedMail;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OrderEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_commande_envoie_un_mail_au_client_a_l_admin_et_au_vendeur(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $seller = User::factory()->create(['role' => 'vendeur']);
        $otherSeller = User::factory()->create(['role' => 'vendeur']);
        $client = User::factory()->create(['role' => 'client']);

        $shop = \App\Models\Shop::create([
            'user_id' => $seller->id,
            'name' => 'Boutique test',
            'description' => 'Boutique',
        ]);

        $product = Product::create([
            'user_id' => $seller->id,
            'shop_id' => $shop->id,
            'name' => 'Casque audio',
            'description' => 'Casque sans fil',
            'price' => 25000,
            'stock' => 5,
        ]);

        $this->actingAs($client, 'sanctum')
            ->postJson('/api/orders', [
                'order_type' => 'purchase',
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 2],
                ],
            ])
            ->assertCreated();

        Mail::assertSent(OrderPlacedMail::class, 3);

        Mail::assertSent(OrderPlacedMail::class, fn ($mail) =>
            $mail->hasTo($client->email) && $mail->audience === 'client');

        Mail::assertSent(OrderPlacedMail::class, fn ($mail) =>
            $mail->hasTo($admin->email) && $mail->audience === 'admin');

        Mail::assertSent(OrderPlacedMail::class, fn ($mail) =>
            $mail->hasTo($seller->email) && $mail->audience === 'vendeur');

        Mail::assertNotSent(OrderPlacedMail::class, fn ($mail) =>
            $mail->hasTo($otherSeller->email));
    }

    public function test_le_mail_se_genere_correctement(): void
    {
        $seller = User::factory()->create(['role' => 'vendeur']);
        $client = User::factory()->create(['role' => 'client']);

        $shop = \App\Models\Shop::create([
            'user_id' => $seller->id,
            'name' => 'Boutique test',
            'description' => 'Boutique',
        ]);

        $product = Product::create([
            'user_id' => $seller->id,
            'shop_id' => $shop->id,
            'name' => 'Casque audio',
            'description' => 'Casque sans fil',
            'price' => 25000,
            'stock' => 5,
        ]);

        $order = \App\Models\Order::create([
            'user_id' => $client->id,
            'status' => 'pending',
            'order_type' => 'purchase',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 25000,
        ]);

        $html = (new OrderPlacedMail($order, $client, 'client'))->render();

        $this->assertStringContainsString('Casque audio', $html);
        $this->assertStringContainsString('50 000', $html);
        $this->assertStringContainsString('#' . $order->id, $html);
    }
}
