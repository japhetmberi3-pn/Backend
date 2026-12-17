<?php

namespace Tests\Feature;

use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\CrmFollowup;
use App\Models\Backoffice\RingoverCall;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffNotification;
use App\Models\Backoffice\StaffUser;
use App\Models\SupportTicket;
use App\Services\Settings;
use App\Support\AppContext;
use Illuminate\Support\Facades\Http;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Ringover : signature des webhooks, journal des appels, rapprochement, suites et confidentialité. */
class RingoverTest extends PharmaTestCase
{
    use CreatesShopData;

    private const KEY = 'cle-webhook-de-test';
    private const URL = 'https://api.pharmaconnect.test/api/backoffice/webhooks/ringover';
    private const CALLER = '242061234567';

    protected function setUp(): void
    {
        parent::setUp();
        AppContext::use(AppContext::PHARMA);
        config(['services.ringover.key' => 'cle-api-secrete', 'services.ringover.webhook_key' => self::KEY, 'services.ringover.webhook_url' => self::URL]);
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

    private function raw(string $body, array $headers)
    {
        AppContext::use(AppContext::SHOPX); // Ringover n'envoie pas X-App.
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $r = $this->call('POST', '/api/backoffice/webhooks/ringover', [], [], [], $server, $body);
        AppContext::use(AppContext::PHARMA);

        return $r;
    }

    private function v3(string $body, string $key = self::KEY, ?int $time = null): array
    {
        $time ??= now()->timestamp;

        return ['X-Ringover-Webhook-Signature-V3' => base64_encode(hash_hmac('sha256', 'POST' . self::URL . $body . $time, $key, true)), 'X-Ringover-Request-Signature-V3-Timestamp' => (string) $time];
    }

    private function jwt(string $body, string $key = self::KEY, string $alg = 'HS512'): array
    {
        $b = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $head = $b(json_encode(['alg' => $alg, 'typ' => 'JWT'])) . '.' . $b('{"url":"' . self::URL . '","payload":' . $body . '}');

        return ['X-Ringover-Webhook-Signature' => $head . '.' . ($alg === 'none' ? '' : $b(hash_hmac('sha512', $head, $key, true)))];
    }

    private function event(string $event, array $data = [], string $resource = 'call')
    {
        $body = json_encode(['event' => $event, 'resource' => $resource, 'timestamp' => microtime(true), 'data' => $data + [
            'call_id' => 1234567890987654321, 'start_time' => now()->timestamp, 'direction' => 'inbound', 'from_number' => self::CALLER, 'to_number' => '242222810000', 'is_internal' => false, 'is_anonymous' => false,
        ], 'attempt' => 0]);

        return $this->raw($body, $this->v3($body))->assertOk();
    }

    public function test_un_webhook_non_signe_ou_falsifie_est_refuse(): void
    {
        $body = '{"event":"ringing","resource":"call","timestamp":1.5,"data":{"call_id":18446744073709551615,"direction":"inbound","from_number":"242061234567","to_number":"242222810000","start_time":' . now()->timestamp . '}}';
        $tampered = str_replace('061234567', '069999999', $body);

        $this->raw($body, [])->assertUnauthorized();
        $this->raw($body, $this->v3($body, 'mauvaise-cle'))->assertUnauthorized();
        $this->raw($tampered, $this->v3($body))->assertUnauthorized();
        $this->raw($body, $this->v3($body, self::KEY, now()->subDay()->timestamp))->assertUnauthorized();
        $this->raw($body, $this->jwt($body, 'mauvaise-cle'))->assertUnauthorized();
        $this->raw($body, $this->jwt($body, self::KEY, 'none'))->assertUnauthorized();
        $this->raw($tampered, $this->jwt($body))->assertUnauthorized();
        config(['services.ringover.webhook_key' => null]);
        $this->raw($body, $this->v3($body, ''))->assertUnauthorized();
        $this->assertSame(0, RingoverCall::count());

        // Les deux signatures officielles passent ; un identifiant de 64 bits n'est pas arrondi.
        config(['services.ringover.webhook_key' => self::KEY]);
        $this->raw($body, $this->jwt($body))->assertOk();
        $this->raw($body, $this->v3($body))->assertOk();
        $this->assertSame(['18446744073709551615'], RingoverCall::pluck('call_id')->all());
    }

    public function test_appel_entrant_d_un_prospect_de_bout_en_bout(): void
    {
        $alice = $this->member('commercial', ['ringover_user_id' => 77]);
        $h = $this->login($alice);
        $other = $this->login($this->member('commercial'));
        $account = $this->req('POST', '/crm/accounts', ['name' => 'Pharmacie du Plateau', 'phone' => '06 123 45 67'], $h)->assertCreated()->json('account.id');

        $this->event('ringing', ['user_id' => 77]);
        $this->req('GET', '/calls/live', [], $h)->assertOk()->assertJsonPath('calls.0.contact_label', 'Pharmacie du Plateau')->assertJsonPath('calls.0.status', 'ringing')->assertJsonPath('calls.0.crm_account_id', $account);
        $this->req('GET', '/calls/live', [], $other)->assertJsonCount(0, 'calls');
        $this->event('answered', ['user_id' => 77]);
        $this->event('answered', ['user_id' => 77]); // renvoyé par Ringover
        $this->event('hangup', ['user_id' => 77, 'duration_in_seconds' => 95, 'hangup_time' => now()->timestamp]);
        $this->event('hangup', ['user_id' => 77, 'duration_in_seconds' => 95, 'hangup_time' => now()->timestamp]);

        $call = RingoverCall::sole();
        $this->assertSame(['completed', 95, $alice->id, $account], [$call->status, $call->duration, $call->staff_user_id, $call->crm_account_id]);
        $this->assertSame(1, CrmActivity::where('type', 'appel')->count());
        $this->assertSame('contacte', CrmAccount::find($account)->stage);

        // Compte rendu + relance ; l'autre commercial n'y a pas accès.
        $this->req('GET', "/calls/{$call->id}", [], $other)->assertNotFound();
        $this->req('POST', "/calls/{$call->id}/report", ['report' => 'x'], $other)->assertNotFound();
        $this->req('POST', "/calls/{$call->id}/report", ['report' => 'Souhaite une démonstration', 'outcome' => 'interesse', 'next' => ['type' => 'visite', 'due_at' => now()->addDay()->toIso8601String()]], $h)->assertOk();
        $this->assertSame('Souhaite une démonstration', CrmActivity::where('type', 'appel')->sole()->body);
        $this->assertSame(1, CrmFollowup::where('type', 'visite')->count());
        $this->req('GET', '/calls/live', [], $h)->assertJsonCount(0, 'calls');
    }

    public function test_appel_manque_notifie_puis_rappel_abouti(): void
    {
        $alice = $this->member('commercial', ['ringover_user_id' => 77]);
        $support = $this->member('support');
        $h = $this->login($alice);

        // Numéro inconnu : toute l'équipe qui voit les appels est prévenue, et chacun peut le reprendre.
        $this->event('ringing');
        $this->event('missed', ['reason' => 'OUT_PLANNING']);
        $this->event('voicemail', ['duration_in_seconds' => 12]);
        $this->assertSame('voicemail', RingoverCall::sole()->status);
        $this->assertSame(1, StaffNotification::where('staff_user_id', $support->id)->where('type', 'calls')->count());
        $this->req('GET', '/calls?status=to_call_back', [], $h)->assertJsonPath('total', 1)->assertJsonPath('to_call_back', 1);

        // Prospect créé depuis l'appel : l'appel rejoint sa fiche.
        $account = $this->req('POST', '/crm/accounts', ['name' => 'Pharmacie Talangaï', 'phone' => '+' . self::CALLER], $h)->assertCreated()->json('account.id');
        $this->assertSame($account, RingoverCall::sole()->crm_account_id);

        // Rappel sans réponse, puis abouti : l'appel manqué n'est plus à traiter.
        $out = ['direction' => 'outbound', 'from_number' => '242222810000', 'to_number' => self::CALLER, 'user_id' => 77];
        $this->event('hangup', ['call_id' => 2, 'duration_in_seconds' => 0] + $out);
        $this->assertSame('no_answer', RingoverCall::firstWhere('call_id', '2')->status);
        $this->assertSame(1, CrmAccount::find($account)->unanswered_count);
        $this->req('GET', '/calls?status=to_call_back', [], $h)->assertJsonPath('total', 1);
        $this->event('answered', ['call_id' => 3] + $out);
        $this->event('hangup', ['call_id' => 3, 'duration_in_seconds' => 40] + $out);
        $this->req('GET', '/calls?status=to_call_back', [], $h)->assertJsonPath('total', 0);
        $this->assertSame(0, CrmAccount::find($account)->unanswered_count);
    }

    public function test_evenements_dans_le_desordre_et_appels_ignores(): void
    {
        $this->event('hangup', ['duration_in_seconds' => 30]);
        $this->event('answered');
        $this->event('ringing');
        $this->assertSame('completed', RingoverCall::sole()->status);
        $this->event('ringing', ['call_id' => 5, 'is_internal' => true]);
        $this->event('sent', ['call_id' => 6], 'sms');
        $this->event('ringing', ['call_id' => "1' OR 1=1"]);
        $this->assertSame(1, RingoverCall::count());
        $this->event('missed', ['call_id' => 7, 'from_number' => 'anonymous', 'is_anonymous' => true]);
        $this->assertNull(RingoverCall::firstWhere('call_id', '7')->contact_number);
    }

    public function test_identification_d_une_pharmacie_et_d_un_client_puis_demande_d_assistance(): void
    {
        $shop = $this->seller()->shop;
        $shop->update(['description' => "Adresse : 1 rue A, Brazzaville\nTéléphone : 05 555 12 34"]);
        $client = $this->client(['name' => 'Mme Bouanga']);
        $o = $this->actingAs($client, 'sanctum')->postJson('/api/orders', ['order_type' => 'purchase', 'payment_method' => 'cash_on_delivery',
            'items' => [['product_id' => $this->productOf($this->seller())->id, 'quantity' => 1]]], $this->pharmaHeaders())->assertCreated()->json('order.id');
        \App\Models\Order::whereKey($o)->update(['phone' => '06 700 11 22']);

        $this->event('missed', ['call_id' => 10, 'from_number' => '242055551234']);
        $this->event('missed', ['call_id' => 11, 'from_number' => '242067001122']);
        $fromShop = RingoverCall::firstWhere('call_id', '10');
        $fromClient = RingoverCall::firstWhere('call_id', '11');
        $this->assertSame([$shop->id, $shop->name], [$fromShop->shop_id, $fromShop->contact_label]);
        $this->assertSame([$client->id, 'Mme Bouanga'], [$fromClient->user_id, $fromClient->contact_label]);

        $h = $this->login($this->member('support'));
        $this->req('GET', "/calls/{$fromClient->id}", [], $h)->assertOk()->assertJsonPath('client.name', 'Mme Bouanga')->assertJsonCount(1, 'client.orders');
        $body = ['subject' => 'Commande non reçue', 'category' => 'commande', 'message' => 'La cliente attend sa commande depuis hier.'];
        $this->req('POST', "/calls/{$fromClient->id}/ticket", $body, $h)->assertCreated();
        $this->req('POST', "/calls/{$fromClient->id}/ticket", $body, $h)->assertUnprocessable();
        $t = SupportTicket::sole();
        $this->assertSame([$client->id, 'Mme Bouanga (par téléphone)'], [$t->user_id, $t->requester_name]);
        $this->assertNotNull($fromClient->fresh()->handled_at);
        // Un commercial ne voit pas la fiche du client (pas de permission « users.view »).
        $this->req('GET', "/calls/{$fromClient->id}", [], $this->login($this->member('commercial')))->assertOk()->assertJsonPath('client', null);
    }

    public function test_appel_en_un_clic(): void
    {
        Http::fake(['public-api.ringover.com/v2/callback' => Http::response('{"call_id":9223372036854775809,"channel_id":1}')]);
        $alice = $this->member('commercial');
        $h = $this->login($alice);
        $this->req('POST', '/calls/dial', ['number' => '06 123 45 67'], $h)->assertUnprocessable(); // pas de ligne reliée
        Http::assertNothingSent();

        $alice->update(['ringover_user_id' => 77, 'ringover_number' => '242222810000']);
        $this->req('POST', '/calls/dial', ['number' => 'abc'], $h)->assertUnprocessable();
        $this->req('POST', '/calls/dial', ['number' => '06 123 45 67'], $h)->assertCreated();
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'cle-api-secrete') && $r['to_number'] === 242061234567 && $r['from_number'] === 242222810000);
        $this->assertSame(['9223372036854775809', $alice->id, 'outbound'], array_values(RingoverCall::sole()->only(['call_id', 'staff_user_id', 'direction'])));
        $this->req('POST', '/calls/dial', ['number' => '06 123 45 67'], $this->login($this->member('finance')))->assertForbidden();
    }

    public function test_enregistrements_coupes_par_defaut_et_acces_restreint(): void
    {
        $link = 'https://cdn.ringover.com/v2/public/download/types/records/1/a';
        $this->event('hangup', ['duration_in_seconds' => 30, 'record' => 'https://cdn.ringover.com/public.mp3']);
        $after = fn () => $this->event('record_available', ['private_record_link' => $link, 'record_link' => 'https://cdn.ringover.com/public.mp3'], 'aftercall');
        $after();
        $this->event('summary_available', ['summary' => 'Résumé'], 'aftercall');
        $this->assertSame([null, null], [RingoverCall::sole()->record_url, RingoverCall::sole()->summary]);

        Settings::put(['call_recordings_enabled' => true, 'call_transcripts_enabled' => true]);
        $this->event('record_available', ['private_record_link' => 'https://ringover.com.pirate.test/x'], 'aftercall');
        $this->assertNull(RingoverCall::sole()->record_url, 'la clé d’API ne part jamais vers un autre domaine');
        $after();
        $this->event('summary_available', ['summary' => 'Résumé'], 'aftercall');
        Http::fake([$link => Http::response('audio')]);
        $id = RingoverCall::sole()->id;

        $sup = $this->login($this->member('support'));
        $this->req('GET', "/calls/{$id}", [], $sup)->assertOk()->assertJsonPath('call.has_recording', false)->assertJsonPath('call.summary', null)->assertDontSee('cdn.ringover.com');
        $this->req('GET', "/calls/{$id}/recording", [], $sup)->assertForbidden();
        $adm = $this->login($this->member('admin_general'));
        $this->req('GET', "/calls/{$id}", [], $adm)->assertJsonPath('call.has_recording', true)->assertJsonPath('call.summary', 'Résumé')->assertDontSee('cdn.ringover.com');
        $this->assertSame('audio', $this->req('GET', "/calls/{$id}/recording", [], $adm)->assertOk()->getContent());
        $this->assertTrue(StaffAuditLog::where('action', 'call.recording_played')->exists());

        // Durées de conservation.
        $this->travel(91)->days();
        $this->artisan('calls:purge')->assertSuccessful();
        $this->assertSame([null, null], [RingoverCall::sole()->record_url, RingoverCall::sole()->summary]);
        $this->travel(24)->months();
        $this->artisan('calls:purge');
        $this->assertSame(0, RingoverCall::count());
    }

    public function test_configuration_synchronisation_et_simulation(): void
    {
        $alice = $this->member('commercial', ['email' => 'alice@pc.test']);
        Http::fake([
            'public-api.ringover.com/v2/users' => Http::response(['list_count' => 1, 'list' => [['user_id' => 77, 'firstname' => 'Alice', 'lastname' => 'M', 'email' => 'Alice@pc.test', 'numbers' => [['number' => 242222810000]]]]]),
            'public-api.ringover.com/v2/calls*' => Http::response(['call_list' => [
                ['call_id' => '21', 'direction' => 'in', 'is_answered' => true, 'last_state' => 'ANSWERED', 'start_time' => now()->subHour()->toIso8601String(), 'answered_time' => now()->subHour()->toIso8601String(), 'end_time' => now()->subMinutes(58)->toIso8601String(), 'incall_duration' => 110, 'from_number' => self::CALLER, 'to_number' => '242222810000', 'user' => ['user_id' => 77, 'email' => 'alice@pc.test']],
                ['call_id' => '20', 'direction' => 'in', 'is_answered' => false, 'last_state' => 'MISSED', 'start_time' => now()->subHours(2)->toIso8601String(), 'answered_time' => null, 'end_time' => now()->subHours(2)->toIso8601String(), 'incall_duration' => null, 'from_number' => self::CALLER, 'to_number' => '242222810000', 'user' => null],
            ]]),
        ]);
        $this->req('GET', '/telephony', [], $this->login($this->member('support')))->assertForbidden();
        $h = $this->login($this->member('admin_general'));
        $this->req('GET', '/telephony', [], $h)->assertOk()->assertJsonPath('api_key', true)->assertDontSee('cle-api-secrete')->assertDontSee(self::KEY);
        $this->req('POST', '/telephony/sync-users', [], $h)->assertOk();
        $this->assertSame([77, '242222810000'], [$alice->fresh()->ringover_user_id, $alice->fresh()->ringover_number]);

        $this->artisan('ringover:sync')->assertSuccessful();
        $this->artisan('ringover:sync')->assertSuccessful();
        $this->assertSame(['20' => 'missed', '21' => 'completed'], RingoverCall::orderBy('call_id')->pluck('status', 'call_id')->all());
        $this->assertNotNull(RingoverCall::firstWhere('call_id', '20')->handled_at, 'rappelé depuis');
        $this->assertSame(110, RingoverCall::firstWhere('call_id', '21')->duration);

        $this->artisan('ringover:simulate', ['numero' => '06 999 88 77', '--manque' => true, '--sonnerie' => 0])->assertSuccessful();
        $this->assertSame(3, RingoverCall::count());
    }
}
