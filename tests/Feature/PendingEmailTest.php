<?php

namespace Tests\Feature;

use App\Mail\OrderPlacedMail;
use App\Models\Order;
use App\Models\PendingEmail;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\OrderMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PendingEmailTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $seller = User::factory()->create(['role' => 'vendeur']);
        $client = User::factory()->create(['role' => 'client']);
        $shop = Shop::create(['user_id' => $seller->id, 'name' => 'B', 'description' => 'B']);
        $product = Product::create([
            'user_id' => $seller->id, 'shop_id' => $shop->id,
            'name' => 'Casque', 'description' => 'C', 'price' => 1000, 'stock' => 10,
        ]);

        return [$admin, $seller, $client, $product];
    }

    public function test_si_gmail_est_indisponible_les_mails_sont_conserves_et_la_commande_passe(): void
    {
        // Mailer "gmail" sans compte connecté : chaque envoi échoue.
        config(['mail.default' => 'gmail']);
        \Illuminate\Support\Facades\Storage::fake('local');

        [, , $client, $product] = $this->makeOrder();

        $this->actingAs($client, 'sanctum')
            ->postJson('/api/orders', [
                'order_type' => 'purchase',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertCreated();

        $this->assertSame(3, PendingEmail::count());
        $this->assertDatabaseHas('pending_emails', ['audience' => 'client', 'user_id' => $client->id]);
        $this->assertStringContainsString('Aucun compte Gmail', PendingEmail::first()->last_error);
    }

    public function test_les_mails_en_attente_sont_renvoyes_puis_supprimes(): void
    {
        [$admin, , $client, $product] = $this->makeOrder();

        $order = Order::create(['user_id' => $client->id, 'status' => 'pending', 'order_type' => 'purchase']);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 1000]);

        PendingEmail::create(['order_id' => $order->id, 'user_id' => $client->id, 'audience' => 'client']);
        PendingEmail::create(['order_id' => $order->id, 'user_id' => $admin->id, 'audience' => 'admin']);

        Mail::fake();

        $this->artisan('emails:retry')
            ->expectsOutput('2 e-mail(s) envoyé(s), 0 toujours en attente.')
            ->assertSuccessful();

        Mail::assertSent(OrderPlacedMail::class, 2);
        Mail::assertSent(OrderPlacedMail::class, fn ($m) => $m->hasTo($client->email) && $m->audience === 'client');
        $this->assertSame(0, PendingEmail::count());
    }

    public function test_un_renvoi_qui_echoue_garde_le_mail_en_attente(): void
    {
        config(['mail.default' => 'gmail']);
        \Illuminate\Support\Facades\Storage::fake('local');

        [, , $client, $product] = $this->makeOrder();

        $order = Order::create(['user_id' => $client->id, 'status' => 'pending', 'order_type' => 'purchase']);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 1000]);
        PendingEmail::create(['order_id' => $order->id, 'user_id' => $client->id, 'audience' => 'client']);

        $result = app(OrderMailer::class)->retryPending();

        $this->assertSame(['sent' => 0, 'remaining' => 1], $result);
        $this->assertSame(2, PendingEmail::first()->attempts);
    }
}
