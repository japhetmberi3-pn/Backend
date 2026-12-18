<?php

namespace Tests\Feature;

use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use App\Models\Backoffice\CrmFollowup;
use App\Models\Backoffice\StaffNotification;
use App\Models\Order;
use App\Services\Crm;
use Illuminate\Http\UploadedFile;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;
use ZipArchive;

/** CRM : messages WhatsApp, import (Excel, CSV), export du portefeuille et santé des partenaires. */
class CrmFilesTest extends PharmaTestCase
{
    use CreatesShopData;

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
    }

    private function member(string $role, string $name = 'Agent'): StaffUser
    {
        return StaffUser::create(['name' => $name, 'email' => $role . uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
    }

    private function login(StaffUser $s): array
    {
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $s->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->assertOk()->json('token'));
    }

    private function req(string $method, string $path, array $data, array $h)
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, '/api/backoffice' . $path, $data, $h);
    }

    private function upload(string $path, UploadedFile $file, array $h, array $extra = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->post('/api/backoffice' . $path, ['file' => $file] + $extra, $h + ['Accept' => 'application/json']);
    }

    /** Petit fichier Excel : textes partagés, numéro tapé comme un nombre. */
    private function xlsx(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'crm') . '.xlsx';
        $strings = [];
        $sheet = '';
        foreach ($rows as $r => $row) {
            $sheet .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $v) {
                $ref = chr(65 + $c) . ($r + 1);
                if (is_int($v)) {
                    $sheet .= "<c r=\"{$ref}\"><v>{$v}</v></c>";
                } elseif ($v !== null) {
                    $strings[] = htmlspecialchars($v, ENT_XML1);
                    $sheet .= "<c r=\"{$ref}\" t=\"s\"><v>" . (count($strings) - 1) . '</v></c>';
                }
            }
            $sheet .= '</row>';
        }
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Pharmacies" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/feuille.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . implode('', array_map(fn ($s) => "<si><t>{$s}</t></si>", $strings)) . '</sst>');
        $zip->addFromString('xl/worksheets/feuille.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheet . '</sheetData></worksheet>');
        $zip->close();

        return new UploadedFile($path, 'pharmacies.xlsx', null, null, true);
    }

    public function test_message_whatsapp_note_sans_compter_comme_un_contact(): void
    {
        $alice = $this->login($this->member('commercial', 'Alice'));
        $bob = $this->login($this->member('commercial', 'Bob'));
        $id = $this->req('POST', '/crm/accounts', ['name' => 'Pharmacie du Plateau', 'phone' => '06 123 45 67'], $alice)->assertCreated()->json('account.id');

        $this->req('GET', '/crm/options', [], $alice)->assertJsonPath('whatsapp_templates.0.key', 'presentation');
        $this->req('POST', "/crm/accounts/{$id}/whatsapp", ['number' => '+242069999999', 'message' => 'x'], $alice)->assertUnprocessable();
        $this->req('POST', "/crm/accounts/{$id}/whatsapp", ['number' => '+242061234567', 'message' => 'x'], $bob)->assertNotFound();
        $this->req('POST', "/crm/accounts/{$id}/whatsapp", ['number' => '+242061234567', 'message' => 'Bonjour, je suis Alice de PharmaConnect.'], $alice)->assertCreated();

        $sent = CrmActivity::where('type', 'whatsapp')->sole();
        $this->assertSame(['Bonjour, je suis Alice de PharmaConnect.', true], [$sent->body, $sent->meta['sent']]);
        $this->assertSame(['nouveau', null], [CrmAccount::find($id)->stage, CrmAccount::find($id)->last_contact_at]);

        // La réponse se note comme un échange : la fiche avance.
        $this->req('POST', "/crm/accounts/{$id}/activities", ['type' => 'whatsapp', 'outcome' => 'interesse', 'body' => 'Demande une démonstration'], $alice)->assertCreated();
        $this->assertSame('contacte', CrmAccount::find($id)->stage);
    }

    public function test_import_excel_avec_doublons_et_erreurs(): void
    {
        $boss = $this->login($this->member('superviseur_commercial', 'Chef'));
        $alice = $this->member('commercial', 'Alice');
        $this->req('POST', '/crm/accounts', ['name' => 'Pharmacie Mavré', 'phone' => '05 555 12 34', 'city' => 'Brazzaville'], $boss)->assertCreated();

        $rows = [
            ['Nom de la pharmacie', 'Titulaire', 'Téléphone', 'Quartier', 'Ville', 'Commercial', 'Divers'],
            ['Pharmacie du Plateau', 'Dr Okemba', 61234567, 'Plateau', 'Brazzaville', $alice->email, 'ignoré'],
            ['Pharmacie Talangaï', null, '+242 06 700 11 22', null, 'Brazzaville', 'Inconnu', null],
            ['Pharmacie Mavre', null, null, null, 'brazzaville', null, null],
            ['Grande Pharmacie', null, '055551234', null, 'Pointe-Noire', null, null],
            [null, 'Sans nom', '06 111 22 33', null, null, null, null],
            ['Pharmacie Mbota', null, 'abc', null, 'Dolisie', null, null],
            ['Pharmacie du Plateau', null, '06 123 45 67', null, 'Brazzaville', null, null],
        ];

        // Un commercial ne peut pas importer ; l'aperçu ne crée rien.
        $this->upload('/crm/import/preview', $this->xlsx($rows), $this->login($alice))->assertForbidden();
        $preview = $this->upload('/crm/import/preview', $this->xlsx($rows), $boss)->assertOk();
        $preview->assertJsonPath('counts', ['new' => 2, 'duplicate' => 3, 'error' => 2])
            ->assertJsonPath('rows.0.data.phone', '061234567')->assertJsonPath('rows.0.owner_id', $alice->id)
            ->assertJsonPath('rows.1.reason', 'Commercial inconnu : Inconnu')
            ->assertJsonPath('rows.2.status', 'duplicate')->assertJsonPath('rows.3.status', 'duplicate')->assertJsonPath('rows.6.reason', 'En double dans le fichier');
        $this->assertSame(1, CrmAccount::count());

        $this->upload('/crm/import', $this->xlsx($rows), $boss, ['source' => 'terrain'])->assertOk()->assertJsonPath('created', 2);
        $plateau = CrmAccount::firstWhere('name', 'Pharmacie du Plateau');
        $this->assertSame(['242061234567', 'Dr Okemba', 'Plateau', $alice->id, 'terrain', 'nouveau'], [$plateau->phone_e164, $plateau->contact_name, $plateau->neighborhood, $plateau->owner_id, $plateau->source, $plateau->stage]);
        $this->assertNull(CrmAccount::firstWhere('name', 'Pharmacie Talangaï')->owner_id);

        // Réimporter le même fichier ne crée rien.
        $this->upload('/crm/import', $this->xlsx($rows), $boss)->assertUnprocessable();
        $this->assertSame(3, CrmAccount::count());
    }

    public function test_import_csv_excel_francais_et_fichiers_refuses(): void
    {
        $boss = $this->login($this->member('superviseur_commercial', 'Chef'));
        $csv = mb_convert_encoding("Pharmacie;Téléphone;Ville\nPharmacie Moungali;06 222 33 44;Brazzaville\nPharmacie Poto-Poto;;Brazzaville\n", 'Windows-1252', 'UTF-8');
        $this->upload('/crm/import', UploadedFile::fake()->createWithContent('liste.csv', $csv), $boss)->assertOk()->assertJsonPath('created', 2);
        $this->assertSame('242062223344', CrmAccount::firstWhere('name', 'Pharmacie Moungali')->phone_e164);

        $this->upload('/crm/import/preview', UploadedFile::fake()->createWithContent('liste.csv', "Téléphone,Ville\n061234567,Brazzaville\n"), $boss)->assertUnprocessable()->assertJsonPath('message', 'Colonne du nom introuvable. Le fichier doit avoir une colonne « Nom » ou « Pharmacie ».');
        $this->upload('/crm/import/preview', UploadedFile::fake()->createWithContent('liste.pdf', '%PDF'), $boss)->assertUnprocessable();
        $this->upload('/crm/import/preview', UploadedFile::fake()->createWithContent('liste.xlsx', 'pas un zip'), $boss)->assertUnprocessable();
    }

    public function test_export_du_portefeuille_selon_les_droits(): void
    {
        $alice = $this->member('commercial', 'Alice');
        $a = $this->login($alice);
        $b = $this->login($this->member('commercial', 'Bob'));
        $this->req('POST', '/crm/accounts', ['name' => 'Pharmacie du Plateau', 'phone' => '06 123 45 67', 'city' => 'Brazzaville'], $a)->assertCreated();
        $this->req('POST', '/crm/accounts', ['name' => '=HYPERLINK("http://x")', 'city' => 'Brazzaville'], $b)->assertCreated();

        $this->app['auth']->forgetGuards();
        $csv = $this->get('/api/backoffice/crm/accounts/export', $a)->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFNom;Étape;Commercial", $csv);
        $this->assertStringContainsString('"Pharmacie du Plateau";"Nouveau prospect";Alice;"06 123 45 67"', $csv);
        $this->assertStringNotContainsString('HYPERLINK', $csv);

        $this->app['auth']->forgetGuards();
        $all = $this->get('/api/backoffice/crm/accounts/export', $this->login($this->member('superviseur_commercial')))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $all);
    }

    public function test_sante_des_partenaires_alerte_une_seule_fois(): void
    {
        $boss = $this->member('superviseur_commercial', 'Chef');
        $alice = $this->member('commercial', 'Alice');
        $seller = $this->seller();
        $product = $this->productOf($seller);
        AppContext::use(AppContext::BACKOFFICE);
        $a = Crm::linkShop($seller->shop);
        $a->update(['owner_id' => $alice->id, 'integrated_at' => now()->subDays(40)]);
        AppContext::use(AppContext::PHARMA);

        // Rien depuis l'inscription : inactive, relance demain pour Alice, alerte dans l'historique.
        $this->artisan('crm:partner-health')->assertSuccessful();
        $a->refresh();
        $this->assertSame('inactif', $a->health);
        $f = CrmFollowup::where('crm_account_id', $a->id)->sole();
        $this->assertSame([$alice->id, 'appel'], [$f->assigned_to, $f->type]);
        $this->assertSame('Prendre des nouvelles : aucune activité sur PharmaConnect depuis 40 jours.', $f->note);
        $this->assertSame(1, CrmActivity::where('type', 'alerte')->count());
        $this->assertTrue(StaffNotification::where('staff_user_id', $alice->id)->exists());
        $this->artisan('crm:partner-health');
        $this->assertSame(1, CrmActivity::where('type', 'alerte')->count(), 'pas de nouvelle alerte le lendemain');

        $h = $this->login($boss);
        $this->req('GET', '/crm/accounts?kind=partners&attention=at_risk', [], $h)->assertJsonPath('total', 1)->assertJsonPath('data.0.health', 'inactif');

        // Commandes : 5 le mois dernier, 1 ce mois-ci → en baisse (alerte déjà envoyée cette semaine : pas de nouvelle).
        $order = function (int $daysAgo) use ($product) {
            $this->app['auth']->forgetGuards();
            $id = $this->actingAs($this->client(), 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery',
                'items' => [['product_id' => $product->id, 'quantity' => 1]]], $this->pharmaHeaders())->assertCreated()->json('order.id');
            Order::whereKey($id)->update(['created_at' => now()->subDays($daysAgo)]);
        };
        foreach ([41, 42, 43, 44, 45, 2] as $d) {
            $order($d);
        }
        $this->req('GET', "/crm/accounts/{$a->id}", [], $h)->assertJsonPath('activity.orders_30d', 1)->assertJsonPath('activity.orders_prev_30d', 5);
        $this->artisan('crm:partner-health');
        $this->assertSame(['en_baisse', 1, 5], [$a->fresh()->health, $a->fresh()->orders_30d, $a->fresh()->orders_prev_30d]);
        $this->assertSame(1, CrmActivity::where('type', 'alerte')->count());

        // L'activité reprend : de nouveau active.
        foreach ([1, 1, 3, 4] as $d) {
            $order($d);
        }
        $this->artisan('crm:partner-health');
        $this->assertSame('actif', $a->fresh()->health);
    }
}
