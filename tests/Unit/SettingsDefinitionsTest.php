<?php

namespace Tests\Unit;

use App\Services\Reports;
use App\Services\Settings;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Catalogue des paramètres : cohérent, validé, avec des valeurs par défaut sûres. */
class SettingsDefinitionsTest extends TestCase
{
    public function test_chaque_parametre_est_complet_et_coherent(): void
    {
        foreach (Settings::DEFINITIONS as $key => [$group, $label, $type, $default, $rules, $public, $help]) {
            $this->assertArrayHasKey($group, Settings::GROUPS, "{$key} : groupe inconnu");
            $this->assertNotSame('', $label, "{$key} : libellé vide");
            $this->assertContains($type, ['string', 'text', 'int', 'bool', 'email', 'phone', 'url', 'list'], "{$key} : type inconnu");
            $this->assertIsArray($rules, "{$key} : règles absentes");
            $this->assertIsBool($public, "{$key} : visibilité non définie");
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $key);
        }
        // Chaque groupe contient au moins un paramètre.
        foreach (array_keys(Settings::GROUPS) as $group) {
            $this->assertNotEmpty(array_filter(Settings::DEFINITIONS, fn ($d) => $d[0] === $group), "groupe {$group} vide");
        }
    }

    public function test_les_valeurs_par_defaut_passent_leurs_propres_regles(): void
    {
        foreach (array_keys(Settings::DEFINITIONS) as $key) {
            $default = Settings::defaultFor($key);
            if ($default === null) {
                continue;
            }
            $v = Validator::make([$key => $default], [$key => Settings::DEFINITIONS[$key][4]]);
            $this->assertFalse($v->fails(), "{$key} : la valeur par défaut ne respecte pas ses règles");
        }
    }

    public function test_hors_pharmaconnect_les_valeurs_par_defaut_s_appliquent(): void
    {
        // Contexte ShopX (par défaut en test unitaire) : aucun accès à la base, valeurs par défaut.
        $this->assertSame(48, Settings::get('reservation_hours'));
        $this->assertTrue(Settings::bool('delivery_enabled'));
        $this->assertFalse(Settings::bool('maintenance_mode'));
        $this->assertSame([15, 7, 1], Settings::ints('subscription_reminder_days'));
        $this->assertSame(50, Settings::defaultFor('certification_min_products'));
    }

    public function test_les_reglages_de_securite_ne_peuvent_pas_etre_affaiblis(): void
    {
        $fails = fn (string $key, mixed $value) => Validator::make([$key => $value], [$key => Settings::DEFINITIONS[$key][4]])->fails();

        $this->assertTrue($fails('backoffice_max_login_attempts', 0));
        $this->assertTrue($fails('backoffice_max_login_attempts', 21));
        $this->assertTrue($fails('backoffice_session_minutes', 5));
        $this->assertTrue($fails('backoffice_lockout_minutes', 0));
        $this->assertTrue($fails('social_facebook', 'javascript:alert(1)'));
        $this->assertTrue($fails('subscription_reminder_days', '15;DROP'));
        $this->assertFalse($fails('subscription_reminder_days', '30, 7, 1'));
    }

    public function test_tous_les_rapports_sont_declares(): void
    {
        $this->assertSame(['orders', 'sales', 'pharmacies', 'subscriptions', 'stock', 'activity', 'crm', 'calls'], array_keys(Reports::TYPES));
    }
}
