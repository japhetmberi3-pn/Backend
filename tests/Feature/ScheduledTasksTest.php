<?php

namespace Tests\Feature;

use App\Models\UserHistory;
use App\Support\AppContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * Intégration des tâches planifiées : le planning déclare bien chaque tâche à la bonne fréquence,
 * et chaque commande s'exécute sans erreur sur une base PharmaConnect réelle (de test).
 */
class ScheduledTasksTest extends PharmaTestCase
{
    use CreatesShopData;

    public const EXPECTED = [
        'tokens:prune --hours=24' => '0 0 * * *',
        'tokens:prune --app=pharmaconnect --hours=24' => '10 0 * * *',
        'emails:retry' => '*/15 * * * *',
        'emails:retry --app=pharmaconnect' => '*/15 * * * *',
        'stock:report --app=pharmaconnect' => '0 * * * *',
        'reservations:expire --app=pharmaconnect' => '*/15 * * * *',
        'certifications:refresh' => '0 3 * * *',
        'subscriptions:expire' => '30 0 * * *',
        'subscriptions:remind' => '0 8 * * *',
        'history:purge' => '30 2 * * *',
        'history:purge --app=pharmaconnect' => '40 2 * * *',
        'crm:remind' => '*/5 * * * *',
        'crm:remind --overdue' => '0 7 * * *',
        'ringover:sync' => '0 * * * *',
        'calls:purge' => '50 2 * * *',
    ];

    public function test_le_planning_contient_chaque_tache_a_la_bonne_frequence(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->mapWithKeys(fn ($e) => [trim(preg_replace('/^.*artisan.?\s+/', '', $e->command)) => $e->expression]);

        foreach (self::EXPECTED as $command => $cron) {
            $this->assertArrayHasKey($command, $events->all(), "Tâche absente du planning : {$command}");
            $this->assertSame($cron, $events[$command], "Fréquence inattendue pour {$command}");
        }
    }

    public function test_chaque_tache_s_execute_sans_erreur(): void
    {
        Mail::fake();
        AppContext::use(AppContext::PHARMA);
        // Un peu de vraies données pour que les tâches aient du travail.
        $seller = $this->seller();
        $product = $this->productOf($seller, ['stock' => 10]);
        $client = $this->client();
        $this->actingAs($client, 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery', 'items' => [['product_id' => $product->id, 'quantity' => 2]]], $this->pharmaHeaders())->assertCreated();
        UserHistory::record($client, 'search', null, 'doliprane', '/recherche?q=doliprane');
        $this->travel(40)->days();

        foreach (array_keys(self::EXPECTED) as $command) {
            $this->artisan($command)->assertSuccessful();
            AppContext::use(AppContext::PHARMA);
        }

        // Effets attendus : historique de plus de 30 jours purgé, rapport de stock créé.
        $this->assertSame(0, UserHistory::count());
        $this->assertSame(1, \App\Models\StockReport::count());
    }
}
