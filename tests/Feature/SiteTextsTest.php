<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffUser;
use App\Services\SiteTexts;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Module « Textes du site » : l'équipe modifie les textes affichés sur PharmaConnect. */
class SiteTextsTest extends PharmaTestCase
{
    use CreatesShopData;

    private function staff(string $role): array
    {
        $staff = StaffUser::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.cg', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    public function test_modifier_retablir_et_publier_les_textes(): void
    {
        $h = $this->staff('super_admin');
        $res = $this->getJson('/api/backoffice/texts', $h)->assertOk();
        $this->assertCount(count(SiteTexts::DEFINITIONS), $res->json('texts'));
        $this->assertSame('Connexion', collect($res->json('texts'))->firstWhere('key', 'login.title')['value']);

        // Le site ne reçoit rien tant que rien n'est modifié.
        $this->assertSame([], $this->getJson('/api/site', $this->pharmaHeaders())->assertOk()->json('texts'));

        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => '  Bienvenue  ', 'menu.orders' => 'Mes achats', 'inconnu' => 'x']], $h)->assertOk();
        $site = $this->getJson('/api/site', $this->pharmaHeaders())->json('texts');
        $this->assertSame(['login.title' => 'Bienvenue', 'menu.orders' => 'Mes achats'], collect($site)->sortKeys()->all());
        $this->assertSame(1, StaffAuditLog::where('action', 'texts.updated')->count());

        // Vide ou identique au texte d'origine : texte d'origine rétabli.
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => '', 'menu.orders' => 'Mes commandes']], $h)->assertOk()
            ->assertJsonPath('texts.' . array_search('login.title', array_keys(SiteTexts::DEFINITIONS)) . '.modified', false);
        $this->assertSame([], $this->getJson('/api/site', $this->pharmaHeaders())->json('texts'));
    }

    public function test_validation_et_droits(): void
    {
        $h = $this->staff('super_admin');
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => str_repeat('a', 61)]], $h)
            ->assertUnprocessable()->assertJsonPath('errors', ['texts.login.title' => ['Texte trop long : 60 caractères au maximum.']]);
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => ['x']]], $h)->assertUnprocessable();
        $this->patchJson('/api/backoffice/texts', ['texts' => ['inconnu' => 'x']], $h)->assertUnprocessable();

        // Un texte avec du HTML est gardé tel quel (le site l'affiche comme du texte, sans l'exécuter).
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => '<script>x</script>']], $h)->assertOk();
        $this->assertSame('<script>x</script>', SiteTexts::get('login.title'));

        $this->getJson('/api/backoffice/texts', $this->staff('support'))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/backoffice/texts', ['texts' => ['login.title' => 'x']], $this->backofficeHeaders())->assertUnauthorized();
    }

    public function test_descriptions_des_medicaments_sur_toutes_les_fiches(): void
    {
        \App\Support\AppContext::use(\App\Support\AppContext::PHARMA);
        $a = $this->seller();
        $b = $this->seller();
        $p1 = $this->productOf($a, ['name' => 'Doliprane', 'dosage' => '500 mg', 'dci' => 'Paracétamol', 'description' => "Catégorie : Douleur et fièvre\nAncien texte"]);
        $p2 = $this->productOf($b, ['name' => 'doliprane ', 'dosage' => '500 mg', 'description' => null]);
        $other = $this->productOf($a, ['name' => 'Doliprane', 'dosage' => '1000 mg', 'description' => 'Autre dosage']);

        $h = $this->staff('super_admin');
        $list = $this->getJson('/api/backoffice/product-descriptions?q=doli', $h)->assertOk();
        $this->assertSame(2, $list->json('meta.total')); // 500 mg et 1000 mg
        $row = collect($list->json('data'))->firstWhere('dosage', '500 mg');
        $this->assertSame(2, $row['products']);
        $this->assertSame('Ancien texte', $row['description']);

        $this->patchJson('/api/backoffice/product-descriptions', ['product_id' => $p1->id, 'description' => 'Contre la douleur et la fièvre.<script>x</script>'], $h)->assertOk()->assertJsonPath('products', 2);
        $this->assertSame("Catégorie : Douleur et fièvre\nContre la douleur et la fièvre.x", $p1->fresh()->description); // catégorie gardée, balises retirées
        $this->assertSame('Contre la douleur et la fièvre.x', $p2->fresh()->description);
        $this->assertSame('Autre dosage', $other->fresh()->description); // autre dosage : inchangé
        $this->assertTrue(StaffAuditLog::where('action', 'product.description_updated')->exists());

        // Vide : retour à la description automatique, la catégorie reste.
        $this->patchJson('/api/backoffice/product-descriptions', ['product_id' => $p1->id, 'description' => ''], $h)->assertOk();
        $this->assertSame('Catégorie : Douleur et fièvre', $p1->fresh()->description);
        $this->assertNull($p2->fresh()->description);

        // Sans la permission « contenus » : refusé.
        $this->getJson('/api/backoffice/product-descriptions', $this->staff('support'))->assertForbidden();
    }

    public function test_photo_des_medicaments_sur_toutes_les_fiches(): void
    {
        \App\Support\AppContext::use(\App\Support\AppContext::PHARMA);
        \Illuminate\Support\Facades\Storage::fake('public');
        $a = $this->seller();
        $b = $this->seller();
        $p1 = $this->productOf($a, ['name' => 'Ibucap', 'dosage' => '200 mg']);
        $p2 = $this->productOf($b, ['name' => 'ibucap', 'dosage' => '200 mg']);
        $other = $this->productOf($a, ['name' => 'Ibucap', 'dosage' => '400 mg']);
        $h = $this->staff('super_admin');

        $file = \Illuminate\Http\UploadedFile::fake()->image('photo.jpg', 800, 600);
        $this->post("/api/backoffice/product-descriptions/{$p1->id}/image", ['image' => $file], $h + ['Accept' => 'application/json'])->assertOk();
        $i1 = $p1->fresh()->image;
        $i2 = $p2->fresh()->image;
        $this->assertNotNull($i1);
        $this->assertNotNull($i2);
        $this->assertNotSame($i1, $i2); // une copie par fiche
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists([$i1, $i2]);
        $this->assertNull($other->fresh()->image); // autre dosage : inchangé
        $row = collect($this->getJson('/api/backoffice/product-descriptions?q=ibu', $h)->json('data'))->firstWhere('dosage', '200 mg');
        $this->assertNotNull($row['image_url']);

        // Un SVG est refusé.
        $svg = \Illuminate\Http\UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post("/api/backoffice/product-descriptions/{$p1->id}/image", ['image' => $svg], $h + ['Accept' => 'application/json'])->assertStatus(422);

        $this->deleteJson("/api/backoffice/product-descriptions/{$p1->id}/image", [], $h)->assertOk();
        $this->assertNull($p1->fresh()->image);
        $this->assertNull($p2->fresh()->image);
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing([$i1, $i2]);

        $this->post("/api/backoffice/product-descriptions/{$p1->id}/image", ['image' => $file], $this->staff('support') + ['Accept' => 'application/json'])->assertForbidden();
    }
}
