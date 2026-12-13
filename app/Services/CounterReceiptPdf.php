<?php

namespace App\Services;

use App\Models\CounterSale;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Reçu de caisse d'une vente au comptoir, au format ticket (80 mm de large).
 * La vente doit être chargée avec items et shop.
 */
class CounterReceiptPdf
{
    use \App\Http\Controllers\Backoffice\Concerns\ShopDetails;

    /** Nom affiché en tête du reçu : celui de la plateforme sur PharmaConnect, « ShopX » sur ShopX. */
    public static function brand(): string
    {
        return \App\Support\AppContext::isPharma() ? (string) Settings::get('platform_name') : 'ShopX';
    }

    public function render(CounterSale $sale): string
    {
        $tempDir = storage_path('app/mpdf');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }
        // Hauteur selon le nombre de lignes : un ticket n'a pas de saut de page.
        $height = 98 + 9 * $sale->items->count() + ($sale->customer_name ? 6 : 0) + ($sale->status === 'cancelled' ? 12 : 0);
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => [80, $height], 'margin_top' => 4, 'margin_bottom' => 4,
            'margin_left' => 4, 'margin_right' => 4, 'default_font' => 'dejavusans', 'tempDir' => $tempDir,
        ]);
        $mpdf->SetTitle('Reçu ' . $sale->number);
        if ($sale->status === 'cancelled') {
            $mpdf->SetWatermarkText('ANNULÉE', 0.15);
            $mpdf->showWatermarkText = true;
        }
        $mpdf->WriteHTML(view('pdf.counter-receipt', [
            'sale' => $sale,
            'contact' => $this->details($sale->shop->description),
            'brand' => self::brand(),
            'method' => CounterSales::METHODS[$sale->payment_method] ?? $sale->payment_method,
            'legal' => collect([Settings::get('company_name'), Settings::get('company_rccm') ? 'RCCM ' . Settings::get('company_rccm') : null, Settings::get('company_niu') ? 'NIU ' . Settings::get('company_niu') : null])->filter()->implode(' · '),
        ])->render());

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
