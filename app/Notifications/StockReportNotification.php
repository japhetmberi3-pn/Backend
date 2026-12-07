<?php

namespace App\Notifications;

use App\Models\StockReport;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Message dans l'application (page Notifications) : résumé de l'état du stock.
 */
class StockReportNotification extends Notification
{
    use Queueable;

    public function __construct(public StockReport $report)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $lines = collect($this->report->lines);
        $out = collect($this->report->watch)->where('current', '<=', 0)->count();
        $low = collect($this->report->watch)->where('current', '>', 0)->count();

        $parts = [$lines->count() . ' produit' . ($lines->count() > 1 ? 's ont' : ' a') . ' baissé (' . $lines->sum('out') . ' unité' . ($lines->sum('out') > 1 ? 's' : '') . ' sorties)'];
        if ($out) {
            $parts[] = $out . ' en rupture';
        }
        if ($low) {
            $parts[] = $low . ' en stock faible';
        }

        return [
            'type' => 'stock_report',
            'message' => 'État du stock : ' . implode(', ', $parts) . '.',
            'report_id' => $this->report->id,
            'lines' => $lines->take(10)->all(),
            'out_of_stock' => $out,
            'low_stock' => $low,
            'url' => '/pharmacie/catalogue',
        ];
    }
}
