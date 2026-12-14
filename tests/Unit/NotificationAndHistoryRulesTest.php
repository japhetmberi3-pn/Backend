<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Models\UserHistory;
use App\Services\ShopHistory;
use App\Services\WebPush;
use App\Support\AppContext;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Règles pures : liens des notifications, chiffrement Web Push, 30 jours, libellés de l'historique. */
class NotificationAndHistoryRulesTest extends TestCase
{
    public function test_les_notifications_n_ouvrent_que_des_pages_du_site(): void
    {
        foreach (['/commandes/4', '/pharmacie/commandes', '/messages?to=3'] as $ok) {
            $this->assertSame($ok, WebPush::safeUrl($ok));
        }
        foreach (['https://pirate.example', '//pirate.example', '/\\pirate', 'javascript:alert(1)', '', null, 42] as $bad) {
            $this->assertSame('/notifications', WebPush::safeUrl($bad), var_export($bad, true));
        }
    }

    public function test_encodage_base64url_et_cles_vapid(): void
    {
        $bytes = random_bytes(65);
        $this->assertSame($bytes, WebPush::b64d(WebPush::b64e($bytes)));
        $this->assertDoesNotMatchRegularExpression('/[+\/=]/', WebPush::b64e($bytes));

        [$public, $private] = WebPush::generateVapidKeys();
        $this->assertSame(65, strlen(WebPush::b64d($public)));
        $this->assertSame("\x04", WebPush::b64d($public)[0]); // point non compressé P-256
        $this->assertSame(32, strlen(WebPush::b64d($private)));
    }

    public function test_chiffrement_avec_sel_et_cle_serveur_fixes_est_deterministe(): void
    {
        $ua = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $server = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $salt = str_repeat("\1", 16);
        $auth = str_repeat("\2", 16);
        $a = WebPush::encrypt('{"title":"x"}', WebPush::rawPublicKey($ua), $auth, $salt, $server);
        $b = WebPush::encrypt('{"title":"x"}', WebPush::rawPublicKey($ua), $auth, $salt, $server);
        $this->assertSame($a, $b);
        $this->assertSame($salt, substr($a, 0, 16));
        // En-tête 86 octets + message + 1 octet de fin + 16 octets d'authentification.
        $this->assertSame(86 + strlen('{"title":"x"}') + 1 + 16, strlen($a));
    }

    public function test_une_commande_terminee_reste_30_jours_chez_le_client(): void
    {
        AppContext::use(AppContext::PHARMA);
        Carbon::setTestNow('2026-12-31 12:00:00');
        $order = fn (string $status, string $updated) => (new Order)->forceFill(['status' => $status, 'updated_at' => Carbon::parse($updated)]);

        $this->assertTrue($order('delivered', '2026-12-02 12:00:00')->visibleToClient());   // 29 jours
        $this->assertFalse($order('delivered', '2026-11-30 12:00:00')->visibleToClient());  // 31 jours
        $this->assertFalse($order('cancelled', '2026-11-01 12:00:00')->visibleToClient());
        $this->assertFalse($order('completed', '2026-11-01 12:00:00')->visibleToClient());
        $this->assertTrue($order('pending', '2026-01-01 12:00:00')->visibleToClient());     // en cours : jamais retirée
        $this->assertTrue($order('shipped', '2026-01-01 12:00:00')->visibleToClient());

        // ShopX n'applique pas cette règle.
        AppContext::use(AppContext::SHOPX);
        $this->assertTrue($order('delivered', '2025-01-01 12:00:00')->visibleToClient());
        Carbon::setTestNow();
    }

    public function test_constantes_et_libelles_de_l_historique(): void
    {
        $this->assertSame(30, UserHistory::RETENTION_DAYS);
        $this->assertSame(30, Order::CLIENT_HISTORY_DAYS);
        $this->assertSame(['search', 'product', 'pharmacy', 'order'], UserHistory::TYPES);
        $this->assertSame(['vente', 'commande', 'stock', 'caisse'], ShopHistory::TYPES);
        foreach (['vente_comptoir', 'annulation_vente', 'commande', 'ajustement', 'expiration', 'retrait_lot'] as $reason) {
            $this->assertArrayHasKey($reason, ShopHistory::MOVEMENT_LABEL, $reason);
        }
        foreach (['pending', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled'] as $status) {
            $this->assertArrayHasKey($status, ShopHistory::STATUS_LABEL, $status);
        }
    }
}
