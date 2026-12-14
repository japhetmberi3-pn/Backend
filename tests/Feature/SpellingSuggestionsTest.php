<?php

namespace Tests\Feature;

use App\Services\SpellingSuggestions;
use App\Support\AppContext;
use Illuminate\Support\Facades\Cache;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

class SpellingSuggestionsTest extends PharmaTestCase
{
    use CreatesShopData;

    public function test_mots_proches_d_une_saisie_mal_orthographiee(): void
    {
        AppContext::use(AppContext::PHARMA);
        Cache::flush();
        $seller = $this->seller();
        $this->productOf($seller, ['name' => 'Doliprane 500', 'dci' => 'Paracétamol']);
        $this->productOf($seller, ['name' => 'Clamoxyl', 'dci' => 'Amoxicilline']);
        $this->productOf($seller, ['name' => 'Coartem', 'dci' => 'Artéméther']);

        $texts = fn (string $q) => array_column(SpellingSuggestions::for($q), 'text');
        $this->assertContains('Paracétamol', $texts('paracetamole'));   // lettre en trop
        $this->assertContains('Paracétamol', $texts('parasetamol'));    // à l'oreille
        $this->assertContains('Amoxicilline', $texts('amoxiciline'));   // lettre doublée oubliée
        $this->assertContains('Doliprane 500', $texts('dolipran'));     // e final oublié
        $this->assertContains('Amoxicilline', $texts('amoxi'));         // début du mot
        $this->assertSame([], $texts('xyzabc'));                         // rien de proche
        $this->assertNotContains('Coartem', $texts('paracetamole'));

        // Par l'API, pour un client connecté.
        $this->actingAs($this->client(), 'sanctum')->getJson('/api/products/suggest?q=clamoxil', $this->pharmaHeaders())
            ->assertOk()->assertJsonPath('suggestions.0.text', 'Clamoxyl');
    }
}
