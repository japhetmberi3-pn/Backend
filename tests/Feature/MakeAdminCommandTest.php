<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\PharmaTestCase;

/**
 * Commande « user:admin » : création, promotion, mot de passe, base visée.
 */
class MakeAdminCommandTest extends PharmaTestCase
{
    public function test_cree_un_admin_dans_la_base_pharmaconnect_seulement(): void
    {
        $this->artisan('user:admin', ['email' => 'Admin@Example.com', '--app' => 'pharmaconnect'])
            ->expectsQuestion('Nom', 'Admin')
            ->expectsQuestion('Mot de passe (8 caractères minimum)', 'motdepasse123')
            ->expectsQuestion('Confirmez le mot de passe', 'motdepasse123')
            ->assertSuccessful();

        $row = DB::connection('pharma')->table('users')->where('email', 'admin@example.com')->first();
        $this->assertSame('admin', $row->role);
        $this->assertTrue(Hash::check('motdepasse123', $row->password));
        $this->assertSame(0, DB::connection('mysql')->table('users')->where('email', 'admin@example.com')->count());
    }

    public function test_promeut_un_compte_existant_sans_toucher_au_mot_de_passe(): void
    {
        $user = User::factory()->create(['role' => 'client', 'email' => 'x@example.com', 'password' => 'ancienmdp123']);

        $this->artisan('user:admin', ['email' => 'x@example.com'])->assertSuccessful();

        $user->refresh();
        $this->assertSame('admin', $user->role);
        $this->assertTrue(Hash::check('ancienmdp123', $user->password));
    }

    public function test_option_password_remplace_le_mot_de_passe(): void
    {
        $user = User::factory()->create(['email' => 'y@example.com']);

        $this->artisan('user:admin', ['email' => 'y@example.com', '--password' => true])
            ->expectsQuestion('Mot de passe (8 caractères minimum)', 'nouveaumdp99')
            ->expectsQuestion('Confirmez le mot de passe', 'nouveaumdp99')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('nouveaumdp99', $user->fresh()->password));
    }

    public function test_refuse_un_mot_de_passe_trop_court_ou_mal_confirme(): void
    {
        $this->artisan('user:admin', ['email' => 'z@example.com'])
            ->expectsQuestion('Nom', 'Z')
            ->expectsQuestion('Mot de passe (8 caractères minimum)', 'court')
            ->assertFailed();

        $this->artisan('user:admin', ['email' => 'z@example.com'])
            ->expectsQuestion('Nom', 'Z')
            ->expectsQuestion('Mot de passe (8 caractères minimum)', 'motdepasse123')
            ->expectsQuestion('Confirmez le mot de passe', 'different123')
            ->assertFailed();

        $this->assertSame(0, User::where('email', 'z@example.com')->count());
        $this->artisan('user:admin', ['email' => 'pas-un-email'])->assertFailed();
    }
}
