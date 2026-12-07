<?php

namespace App\Mail;

use App\Models\StockReport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * E-mail « État du stock » envoyé à la pharmacie 24 h après une baisse de stock.
 */
class StockReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public StockReport $report)
    {
        $this->locale('fr');
    }

    public function envelope(): Envelope
    {
        $out = collect($this->report->watch)->where('current', '<=', 0)->count();

        return new Envelope(
            subject: 'État de votre stock' . ($out ? " — {$out} produit" . ($out > 1 ? 's' : '') . ' en rupture' : ''),
        );
    }

    public function content(): Content
    {
        $tz = config('pharma.timezone', 'Africa/Brazzaville');
        $date = fn ($v) => Carbon::parse($v)->timezone($tz)->locale('fr')->isoFormat('D MMMM YYYY [à] HH:mm');

        return new Content(
            markdown: 'mail.stock.report',
            with: [
                'report' => $this->report,
                'shopName' => $this->report->shop?->name ?? 'votre pharmacie',
                'from' => $date($this->report->period_start),
                'to' => $date($this->report->period_end),
                'lines' => $this->report->lines,
                'watch' => $this->report->watch,
                'url' => rtrim((string) config('services.frontend.url'), '/') . '/pharmacie/catalogue',
            ],
        );
    }
}
