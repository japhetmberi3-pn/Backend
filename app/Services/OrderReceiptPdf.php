<?php

namespace App\Services;

use App\Models\Order;
use App\Support\AppContext;
use Illuminate\Support\Carbon;
use Mpdf\Mpdf;

/**
 * Génère le reçu PDF d'une commande avec mPDF (A4).
 * La commande doit être chargée avec user et items.product.shop.
 */
class OrderReceiptPdf
{
    public const STATUS = [
        'pending' => 'En attente',
        'confirmed' => 'Confirmée',
        'preparing' => 'En préparation',
        'shipped' => 'Prête',
        'delivered' => 'Terminée',
        'cancelled' => 'Annulée',
    ];

    public const PAYMENT_METHOD = [
        'cash_on_delivery' => 'Paiement à la livraison',
        'mobile_money' => 'MTN MoMo / Airtel Money',
    ];

    public const PAYMENT_STATUS = [
        'pending' => 'À régler à la remise',
        'paid' => 'Payée',
        'refunded' => 'Remboursée',
    ];

    public function render(Order $order): string
    {
        $tempDir = storage_path('app/mpdf');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 14,
            'margin_bottom' => 18,
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_footer' => 8,
            'default_font' => 'dejavusans',
            'tempDir' => $tempDir,
        ]);

        $data = $this->data($order);

        $mpdf->SetTitle(($data['paid'] ? 'Reçu de paiement' : 'Reçu de commande') . ' ' . $data['tracking']);
        $mpdf->SetAuthor($data['brand']);
        $mpdf->SetCreator($data['brand']);

        if ($data['cancelled']) {
            $mpdf->SetWatermarkText('ANNULÉE', 0.12);
            $mpdf->showWatermarkText = true;
        }

        $mpdf->SetHTMLFooter(
            '<table width="100%" style="font-size:8pt;color:#7a8a87;border-top:0.2mm solid #e3e8e6;padding-top:2mm"><tr>'
            . '<td>' . e($data['brand']) . ' · N° de suivi ' . e($data['tracking']) . ($data['legal'] ? '<br>' . e($data['legal']) : '') . '</td>'
            . '<td align="right">Page {PAGENO}/{nbpg}</td></tr></table>'
        );

        $mpdf->WriteHTML(view('pdf.order-receipt', $data)->render());

        return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /**
     * Aperçu HTML du même modèle (affiché avant l'impression), sur une page A4 simulée.
     * Le modèle Blade échappe toutes les données ; l'aperçu est affiché sans script (iframe sandbox).
     */
    public function previewHtml(Order $order): string
    {
        $data = $this->data($order);
        $body = view('pdf.order-receipt', $data)->render();
        $watermark = $data['cancelled']
            ? '<div class="wm">ANNULÉE</div>'
            : '';
        $footer = '<table width="100%" class="pf"><tr><td>' . e($data['brand']) . ' · N° de suivi ' . e($data['tracking'])
            . '</td><td align="right">Page 1/1</td></tr></table>';

        return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><title>Aperçu du reçu</title><style>'
            . 'html{background:#e9eeec}'
            . 'body{width:182mm;min-height:269mm;margin:6mm auto;padding:14mm;background:#fff;box-shadow:0 2px 12px rgba(0,0,0,.12);position:relative;box-sizing:content-box}'
            . 'body,body *{font-family:"DejaVu Sans",Verdana,Arial,sans-serif!important}'
            . '.tracking{font-family:"DejaVu Sans Mono",Menlo,Consolas,monospace!important}'
            . 'table{border-collapse:collapse}'
            . '.tracking-box{border-collapse:separate;border-radius:2mm}.tracking-box td{padding:2.5mm 4mm}'
            . 'table.section td{padding:3mm 0}'
            . '.wm{position:absolute;top:40%;left:0;right:0;text-align:center;font-size:90pt;font-weight:bold;color:rgba(0,0,0,.08);transform:rotate(-35deg);pointer-events:none}'
            . '.pf{position:absolute;bottom:8mm;left:14mm;width:182mm;font-size:8pt;color:#7a8a87;border-top:.2mm solid #e3e8e6;padding-top:2mm}'
            . '@media (max-width:820px){body{width:auto;min-height:0;margin:0;padding:6mm;box-shadow:none}.pf{position:static;width:100%;margin-top:8mm}}'
            . '</style></head><body>' . $watermark . $body . $footer . '</body></html>';
    }

    /** Données de la vue, déjà formatées. */
    public function data(Order $order): array
    {
        $tz = config('pharma.timezone', 'Africa/Brazzaville');
        $date = fn ($v) => $v ? Carbon::parse($v)->timezone($tz)->locale('fr')->isoFormat('D MMMM YYYY [à] HH:mm') : '—';
        $money = fn ($v) => number_format((float) $v, 0, ',', ' ') . ' FCFA';

        $items = $order->items->map(fn ($i) => [
            'name' => $i->product?->name ?? "Produit #{$i->product_id} (supprimé)",
            'quantity' => (int) $i->quantity,
            'price' => $money($i->price),
            'total' => $money($i->price * $i->quantity),
        ]);
        $discount = (float) ($order->discount ?? 0);
        $total = max(0, $order->items->sum(fn ($i) => $i->price * $i->quantity) - $discount);

        $shops = $order->items->pluck('product.shop')->filter()->unique('id')->map(fn ($s) => [
            'name' => $s->name,
            'address' => $this->detail($s->description, 'Adresse'),
            'phone' => $this->detail($s->description, 'Téléphone'),
        ])->values();

        $paid = $order->payment_status === 'paid';
        $cancelled = $order->status === 'cancelled';

        return [
            'brand' => AppContext::isPharma() ? \App\Services\Settings::get('platform_name') : 'ShopX',
            // Mentions légales (Paramètres) : raison sociale, RCCM, NIU, adresse.
            'legal' => AppContext::isPharma() ? collect([\App\Services\Settings::get('company_name'), \App\Services\Settings::get('company_rccm') ? 'RCCM ' . \App\Services\Settings::get('company_rccm') : null, \App\Services\Settings::get('company_niu') ? 'NIU ' . \App\Services\Settings::get('company_niu') : null, \App\Services\Settings::get('company_address')])->filter()->implode(' · ') : null,
            'tagline' => AppContext::isPharma() ? 'Pharmacies et médicaments · Congo-Brazzaville' : 'Marketplace',
            'tracking' => $order->tracking_number ?? ('#' . $order->id),
            'order' => $order,
            'paid' => $paid,
            'cancelled' => $cancelled,
            'issued' => $date(now()),
            'created' => $date($order->created_at),
            'paidAt' => $paid && $order->paid_at ? $date($order->paid_at) : null,
            'status' => self::STATUS[$order->status] ?? $order->status,
            'paymentMethod' => self::PAYMENT_METHOD[$order->payment_method] ?? ($order->payment_method ?: '—'),
            'paymentStatus' => self::PAYMENT_STATUS[$order->payment_status ?? 'pending'] ?? $order->payment_status,
            'shops' => $shops,
            'items' => $items,
            'units' => $order->items->sum('quantity'),
            'total' => $money($total),
            'discount' => $discount > 0 ? '− ' . $money($discount) : null,
            'promoCode' => $order->promo_code,
            'due' => $money($cancelled ? 0 : $total),
            'dueLabel' => $paid ? 'Montant payé' : ($cancelled ? 'Montant dû' : 'Reste à payer à la remise'),
            'deliveryDate' => $order->delivery_date
                ? Carbon::parse($order->delivery_date)->locale('fr')->isoFormat('D MMMM YYYY') . ($order->delivery_time ? ' à ' . substr($order->delivery_time, 0, 5) : '')
                : null,
            'address' => collect([$order->address, $order->neighborhood, $order->city])->filter()->join(', '),
        ];
    }

    /** Lit une ligne « Clé : valeur » de la description d'une pharmacie (comme le front). */
    private function detail(?string $description, string $key): ?string
    {
        foreach (preg_split('/\R/u', (string) $description) as $line) {
            if (preg_match('/^\s*([\p{L}\' ]{3,20}?)\s*:\s*(.+)$/u', $line, $m) && mb_strtolower(trim($m[1])) === mb_strtolower($key)) {
                return trim($m[2]);
            }
        }

        return null;
    }
}
