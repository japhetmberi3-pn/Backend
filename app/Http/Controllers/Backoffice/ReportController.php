<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Services\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Rapports (§16) : consultation, export Excel (CSV) et PDF. Chaque export est journalisé. */
class ReportController extends Controller
{
    public function types(Request $request): JsonResponse
    {
        return response()->json(['types' => array_filter(Reports::TYPES, fn ($t) => $this->allowed($request, $t), ARRAY_FILTER_USE_KEY)]);
    }

    private function allowed(Request $request, string $type): bool
    {
        return !isset(Reports::PERMISSIONS[$type]) || $request->user()->hasPermission(Reports::PERMISSIONS[$type]);
    }

    public function show(Request $request, string $type): JsonResponse|Response
    {
        abort_unless(isset(Reports::TYPES[$type]), 404);
        abort_unless($this->allowed($request, $type), 403, 'Ce rapport est réservé à la supervision.');
        $v = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'format' => ['nullable', Rule::in(['json', 'csv', 'pdf'])],
        ]);
        $from = Carbon::parse($v['from'] ?? now()->subDays(30))->startOfDay();
        $to = Carbon::parse($v['to'] ?? now())->endOfDay();
        abort_if($from->diffInDays($to) > 731, 422, 'Période trop longue : deux ans au maximum.');

        $report = Reports::build($type, $from, $to);
        $format = $v['format'] ?? 'json';
        if ($format !== 'json') {
            StaffAuditLog::record('report.exported', null, null, ['rapport' => $report['title'], 'format' => $format, 'période' => "{$report['from']} → {$report['to']}"], null, $report['title']);
        }

        return match ($format) {
            'csv' => $this->csv($report),
            'pdf' => $this->pdf($report),
            default => response()->json($report),
        };
    }

    /** CSV lisible par Excel : séparateur « ; », encodage UTF-8 avec BOM. */
    private function csv(array $r): StreamedResponse
    {
        $name = "rapport-{$r['type']}-{$r['from']}-{$r['to']}.csv";

        return response()->streamDownload(function () use ($r) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [$r['title'] . " — du {$r['from']} au {$r['to']}"], ';');
            fputcsv($out, $r['columns'], ';');
            foreach ($r['rows'] as $row) {
                // Protection contre l'injection de formules dans Excel (= + - @ en début de cellule).
                fputcsv($out, array_map(fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) ? "'" . $c : $c, $row), ';');
            }
            fputcsv($out, [], ';');
            foreach ($r['summary'] as $label => $value) {
                fputcsv($out, [$label, $value], ';');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function pdf(array $r): Response
    {
        $tempDir = storage_path('app/mpdf');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }
        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => count($r['columns']) > 6 ? 'A4-L' : 'A4', 'margin_top' => 12, 'margin_bottom' => 14, 'margin_left' => 10, 'margin_right' => 10, 'default_font' => 'dejavusans', 'tempDir' => $tempDir]);
        $mpdf->SetTitle($r['title']);
        $mpdf->SetHTMLFooter('<table width="100%" style="font-size:7pt;color:#6b7280"><tr><td>' . e(\App\Services\Settings::get('platform_name')) . ' · ' . e($r['title']) . '</td><td align="right">Page {PAGENO}/{nbpg}</td></tr></table>');
        $mpdf->WriteHTML(view('pdf.report', ['r' => $r])->render());

        return response($mpdf->Output('', Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rapport-' . $r['type'] . '-' . $r['from'] . '-' . $r['to'] . '.pdf"',
        ]);
    }
}
