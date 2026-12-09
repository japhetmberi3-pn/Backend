<?php

namespace Tests\Unit;

use App\Models\ProductBatch;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** État d'un lot : en rayon, péremption proche, périmé, épuisé, retiré. */
class ProductBatchStatusTest extends TestCase
{
    private function batch(int $daysToExpiry, int $remaining = 10, bool $withdrawn = false): ProductBatch
    {
        return (new ProductBatch())->forceFill([
            'expiry_date' => Carbon::today()->addDays($daysToExpiry),
            'remaining' => $remaining,
            'withdrawn_at' => $withdrawn ? now() : null,
        ]);
    }

    public function test_etats_selon_la_date_et_le_stock(): void
    {
        $this->assertSame('ok', $this->batch(365)->status());
        $this->assertSame('expiring', $this->batch(30)->status());
        $this->assertSame('expiring', $this->batch(ProductBatch::EXPIRY_ALERT_DAYS)->status());
        $this->assertSame('ok', $this->batch(ProductBatch::EXPIRY_ALERT_DAYS + 1)->status());
        $this->assertSame('expired', $this->batch(-1)->status());
    }

    public function test_un_lot_retire_ou_epuise_prime_sur_la_date(): void
    {
        $this->assertSame('withdrawn', $this->batch(-30, 5, withdrawn: true)->status());
        $this->assertSame('empty', $this->batch(-30, 0)->status());
        $this->assertSame('empty', $this->batch(365, 0)->status());
    }
}
