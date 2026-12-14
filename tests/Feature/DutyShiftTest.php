<?php

namespace Tests\Feature;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use App\Models\DutyShift;
use App\Support\AppContext;
use Tests\CreatesShopData;
use Tests\PharmaTestCase;

/** Pharmacies de garde (§14) : saisie au back-office, publication sur le site. */
class DutyShiftTest extends PharmaTestCase
{
    use CreatesShopData;

    private function as(string $role): array
    {
        $staff = StaffUser::create(['name' => $role, 'email' => $role . uniqid() . '@muzaya.test', 'password' => 'MotDePasse123', 'role_id' => Role::where('slug', $role)->value('id')]);
        $this->app['auth']->forgetGuards();

        return $this->backofficeHeaders($this->postJson('/api/backoffice/login', ['email' => $staff->email, 'password' => 'MotDePasse123'], $this->backofficeHeaders())->json('token'));
    }

    public function test_saisie_publication_et_affichage_sur_le_site(): void
    {
        AppContext::use(AppContext::PHARMA);
        $shop = $this->seller()->shop;
        $other = $this->seller()->shop;
        $h = $this->as('admin_general');

        // Garde en cours pour la 1re pharmacie, garde future pour la 2e.
        $id = $this->postJson('/api/backoffice/duty', ['shop_id' => $shop->id, 'starts_at' => now()->subHour()->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String(), 'note' => 'Garde du week-end'], $h)
            ->assertCreated()->json('shift.id');
        $this->postJson('/api/backoffice/duty', ['shop_id' => $other->id, 'starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(4)->toIso8601String()], $h)->assertCreated();

        // Chevauchement, fin avant début, plus de 31 jours, pharmacie inconnue : refusés.
        $this->postJson('/api/backoffice/duty', ['shop_id' => $shop->id, 'starts_at' => now()->toIso8601String(), 'ends_at' => now()->addHours(2)->toIso8601String()], $h)->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/backoffice/duty', ['shop_id' => $other->id, 'starts_at' => now()->addDays(9)->toIso8601String(), 'ends_at' => now()->addDays(8)->toIso8601String()], $h)->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->postJson('/api/backoffice/duty', ['shop_id' => $other->id, 'starts_at' => now()->addDays(10)->toIso8601String(), 'ends_at' => now()->addDays(50)->toIso8601String()], $h)->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->postJson('/api/backoffice/duty', ['shop_id' => 999999, 'starts_at' => now()->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String()], $h)->assertUnprocessable()->assertJsonValidationErrors('shop_id');

        $this->getJson('/api/backoffice/duty', $h)->assertOk()->assertJsonCount(2, 'shifts')->assertJsonPath('on_duty_now', 1);

        // Site (réservé aux comptes connectés).
        $client = $this->client();
        $p = $this->pharmaHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum');
        $this->getJson('/api/duty', $p)->assertOk()
            ->assertJsonCount(1, 'now')->assertJsonPath('now.0.shop.id', $shop->id)->assertJsonPath('now.0.note', 'Garde du week-end')
            ->assertJsonCount(1, 'upcoming')->assertJsonPath('upcoming.0.shop.id', $other->id);
        $shops = collect($this->getJson('/api/shops', $p)->assertOk()->json())->keyBy('id');
        $this->assertTrue($shops[$shop->id]['on_duty']);
        $this->assertFalse($shops[$other->id]['on_duty']);
        $this->getJson("/api/shops/{$shop->id}", $p)->assertOk()->assertJsonPath('on_duty', true)->assertJsonPath('next_duty.note', 'Garde du week-end');

        // Dépublier la masque du site ; la suppression est journalisée.
        $h = $this->as('admin_general');
        $this->patchJson("/api/backoffice/duty/{$id}", ['shop_id' => $shop->id, 'starts_at' => now()->subHour()->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String(), 'published' => false], $h)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum');
        $this->getJson('/api/duty', $p)->assertOk()->assertJsonCount(0, 'now');
        $h = $this->as('admin_general');
        $this->deleteJson("/api/backoffice/duty/{$id}", [], $h)->assertOk();
        $this->assertSame(1, DutyShift::count());
        $this->assertTrue(\App\Models\Backoffice\StaffAuditLog::where('action', 'duty.deleted')->exists());

        // Une pharmacie suspendue n'apparaît plus de garde.
        $other->forceFill(['account_status' => 'suspended'])->save();
        $this->travel(3)->days();
        $this->travel(2)->hours();
        $this->app['auth']->forgetGuards();
        $this->actingAs($client, 'sanctum');
        $this->getJson('/api/duty', $p)->assertOk()->assertJsonCount(0, 'now');
    }

    public function test_droits(): void
    {
        AppContext::use(AppContext::PHARMA);
        $this->getJson('/api/duty', $this->pharmaHeaders())->assertUnauthorized();
        $this->getJson('/api/backoffice/duty', $this->as('finance'))->assertForbidden();
        $this->getJson('/api/backoffice/duty', $this->as('support'))->assertOk();
        $this->getJson('/api/backoffice/duty', $this->as('super_admin'))->assertOk();
    }
}
