<?php

namespace Tests\Feature;

use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\RingoverCall;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use App\Support\AppContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\PharmaTestCase;

/** Téléphonie sans Ringover : standard téléphonique de l'entreprise et téléphone de l'appareil. */
class PbxTest extends PharmaTestCase
{
    private const TOKEN = 'jeton-du-standard-de-test';

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        config(['services.ringover.key' => null, 'services.ringover.webhook_key' => null, 'services.pbx.token' => self::TOKEN, 'services.pbx.dial_url' => null]);
        Http::preventStrayRequests();
    }

    private function member(string $role, array $extra = []): StaffUser
    {
        return StaffUser::create($extra + ['name' => 'Agent ' . $role, 'email' => $role . uniqid() . '@pc.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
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

    /** Le standard n'envoie pas X-App. */
    private function pbx(array $data, ?string $token = self::TOKEN, string $method = 'POST')
    {
        AppContext::use(AppContext::SHOPX);
        $headers = $token ? ['X-Pbx-Token' => $token] : [];
        $r = $method === 'GET' ? $this->getJson('/api/backoffice/webhooks/pbx?' . http_build_query($data), $headers) : $this->postJson('/api/backoffice/webhooks/pbx', $data, $headers);
        AppContext::use(AppContext::PHARMA);

        return $r;
    }

    public function test_sans_jeton_valide_rien_n_est_enregistre(): void
    {
        $call = ['event' => 'ringing', 'call_id' => 'a1', 'from' => '06 123 45 67'];
        $this->pbx($call, null)->assertUnauthorized();
        $this->pbx($call, 'mauvais')->assertUnauthorized();
        config(['services.pbx.token' => null]);
        $this->pbx($call, '')->assertUnauthorized();
        $this->assertSame(0, RingoverCall::count());
    }

    public function test_appel_entrant_par_le_standard_de_bout_en_bout(): void
    {
        $alice = $this->member('commercial', ['phone_extension' => '201']);
        $h = $this->login($alice);
        $account = $this->req('POST', '/crm/accounts', ['name' => 'Pharmacie du Plateau', 'phone' => '+242 06 123 45 67'], $h)->assertCreated()->json('account.id');

        // Nom de l'appelant pour l'écran des postes, puis sonnerie : la fiche s'affiche dans le back-office.
        AppContext::use(AppContext::SHOPX);
        $this->getJson('/api/backoffice/webhooks/pbx/lookup?number=061234567&token=' . self::TOKEN)->assertOk()
            ->assertJsonPath('name', 'Pharmacie du Plateau')->assertJsonPath('url', rtrim(config('backoffice.frontend_url'), '/') . "/admin/crm/{$account}");
        AppContext::use(AppContext::PHARMA);
        $this->pbx(['event' => 'ringing', 'call_id' => '1734450000.12', 'direction' => 'in', 'from' => '061234567', 'to' => '222810000', 'extension' => '201'])->assertOk()->assertJsonPath('used', true);
        $this->req('GET', '/calls/live', [], $h)->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('calls.0.contact_label', 'Pharmacie du Plateau');

        // Format des standards qui ne savent qu'appeler une adresse.
        $this->pbx(['event' => 'answered', 'call_id' => '1734450000.12', 'extension' => '201', 'token' => self::TOKEN], null, 'GET')->assertOk();
        $this->pbx(['event' => 'hangup', 'call_id' => '1734450000.12', 'duration' => 75, 'extension' => '201'])->assertOk();

        $call = RingoverCall::sole();
        $this->assertSame(['pbx', 'completed', 75, $alice->id, $account], [$call->source, $call->status, $call->duration, $call->staff_user_id, $call->crm_account_id]);
        $this->assertSame('contacte', CrmAccount::find($account)->stage);
        $this->assertSame(1, CrmActivity::where('type', 'appel')->count());
    }

    public function test_appel_manque_et_appels_ignores(): void
    {
        $this->pbx(['event' => 'ringing', 'call_id' => 'b2', 'from' => '+242 05 555 12 34'])->assertOk();
        $this->pbx(['event' => 'hangup', 'call_id' => 'b2'])->assertOk();
        $this->assertSame(['missed', '242055551234'], [RingoverCall::sole()->status, RingoverCall::sole()->contact_number]);
        $this->assertSame(1, RingoverCall::toCallBack()->count());

        $this->pbx(['event' => 'ringing', 'call_id' => 'c3', 'internal' => '1'])->assertJsonPath('used', false);
        $this->pbx(['event' => 'transfer', 'call_id' => 'c4'])->assertJsonPath('used', false);
        $this->pbx(['event' => 'ringing', 'call_id' => "1' OR 1=1"])->assertJsonPath('used', false);
        $this->assertSame(1, RingoverCall::count());
    }

    public function test_appel_avec_le_telephone_de_l_appareil_puis_compte_rendu(): void
    {
        $alice = $this->member('commercial');
        $h = $this->login($alice);
        $account = $this->req('POST', '/crm/accounts', ['name' => 'Pharmacie Moungali', 'phone' => '06 700 11 22'], $h)->assertCreated()->json('account.id');

        $this->req('GET', '/calls/live', [], $h)->assertJsonPath('can_dial', true)->assertJsonPath('dial_mode', 'phone')->assertJsonPath('enabled', true);
        $id = $this->req('POST', '/calls/dial', ['number' => '06 700 11 22'], $h)->assertCreated()->assertJsonPath('mode', 'phone')->json('call_id');
        $this->req('GET', '/calls/live', [], $h)->assertJsonPath('calls.0.id', $id)->assertJsonPath('calls.0.status', 'answered');

        $this->req('POST', "/calls/{$id}/report", ['report' => 'Rappeler lundi', 'outcome' => 'interesse'], $h)->assertOk();
        $call = RingoverCall::find($id);
        $this->assertSame(['phone', 'completed', $account], [$call->source, $call->status, $call->crm_account_id]);
        $this->assertNotNull($call->ended_at);
        $this->assertSame('Rappeler lundi', CrmActivity::where('call_id', $id)->sole()->body);
        $this->assertSame('contacte', CrmAccount::find($account)->stage);
        $this->req('GET', '/calls/live', [], $h)->assertJsonCount(0, 'calls');

        // Pas de réponse, puis appel oublié : clôturé au bout de 3 heures.
        $none = $this->req('POST', '/calls/dial', ['number' => '06 700 11 22'], $h)->json('call_id');
        $this->req('POST', "/calls/{$none}/report", ['outcome' => 'sans_reponse'], $h)->assertOk();
        $this->assertSame('no_answer', RingoverCall::find($none)->status);
        $forgotten = $this->req('POST', '/calls/dial', ['number' => '06 700 11 22'], $h)->json('call_id');
        RingoverCall::whereKey($forgotten)->update(['started_at' => now()->subHours(4)]);
        $this->artisan('calls:close-phoned')->assertSuccessful();
        $this->assertSame('completed', RingoverCall::find($forgotten)->status);
    }

    public function test_appel_en_un_clic_par_le_standard_et_poste_unique(): void
    {
        config(['services.pbx.dial_url' => 'https://standard.test/dial?ext={extension}&to={national}']);
        Http::fake(['standard.test/*' => Http::sequence()->push('OK')->push('KO', 500)]);
        $admin = $this->login($this->member('super_admin'));
        $alice = $this->member('commercial');
        $bob = $this->member('commercial', ['phone_extension' => '202']);

        $this->req('PATCH', "/telephony/users/{$alice->id}", ['phone_extension' => '202'], $admin)->assertUnprocessable();
        $this->req('PATCH', "/telephony/users/{$alice->id}", ['phone_extension' => '201'], $admin)->assertOk();
        $this->req('GET', '/telephony', [], $admin)->assertJsonPath('pbx_token', true)->assertJsonPath('pbx_dial', true);

        $h = $this->login($alice->fresh());
        $this->req('POST', '/calls/dial', ['number' => '+242 06 123 45 67'], $h)->assertCreated()->assertJsonPath('mode', 'pbx');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://standard.test/dial?ext=201&to=061234567');
        $this->assertSame(0, RingoverCall::count()); // le standard enverra lui-même l'appel

        $this->req('POST', '/calls/dial', ['number' => '061234567'], $this->login($bob))->assertStatus(502);
    }
}
