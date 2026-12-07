<?php

namespace Tests\Feature;

use App\Support\AppContext;
use Illuminate\Support\Facades\DB;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/**
 * La purge planifiée des tokens expirés vise aussi la base PharmaConnect.
 */
class PruneTokensTest extends PharmaTestCase
{
    use CreatesShopData;

    public function test_la_purge_pharmaconnect_supprime_les_tokens_expires_de_sa_base(): void
    {
        AppContext::use(AppContext::PHARMA);
        $user = $this->client();
        $old = $user->createToken('vieux', ['*'], now()->subDays(3));
        $fresh = $user->createToken('actif', ['*'], now()->addDay());
        AppContext::use(AppContext::SHOPX);

        $this->artisan('tokens:prune', ['--app' => 'pharmaconnect', '--hours' => 24])->assertSuccessful();

        $ids = DB::connection('pharma')->table('personal_access_tokens')->pluck('id')->all();
        $this->assertNotContains($old->accessToken->id, $ids);
        $this->assertContains($fresh->accessToken->id, $ids);
    }

    public function test_les_taches_sont_planifiees_pour_les_deux_applications(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('tokens:prune --app=pharmaconnect')
            ->expectsOutputToContain('emails:retry --app=pharmaconnect')
            ->assertSuccessful();
    }
}
