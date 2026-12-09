<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
  body { font-family: dejavusans; font-size: 8.5pt; color: #111827; }
  h1 { font-size: 15pt; margin: 0 0 2mm; }
  .muted { color: #6b7280; }
  table.data { width: 100%; border-collapse: collapse; margin-top: 5mm; }
  table.data th { background: #f3f4f6; text-align: left; font-size: 7.5pt; text-transform: uppercase; color: #4b5563; padding: 2mm; border-bottom: 0.3mm solid #d1d5db; }
  table.data td { padding: 1.6mm 2mm; border-bottom: 0.2mm solid #e5e7eb; }
  table.summary { margin-top: 4mm; border-collapse: collapse; }
  table.summary td { padding: 1.2mm 4mm 1.2mm 0; }
</style>
</head>
<body>
  <h1>{{ $r['title'] }}</h1>
  <div class="muted">Période du {{ \Illuminate\Support\Carbon::parse($r['from'])->format('d/m/Y') }} au {{ \Illuminate\Support\Carbon::parse($r['to'])->format('d/m/Y') }} · généré le {{ \Illuminate\Support\Carbon::parse($r['generated_at'])->format('d/m/Y à H:i') }}</div>

  <table class="summary">
    @foreach ($r['summary'] as $label => $value)
      <tr><td class="muted">{{ $label }}</td><td><strong>{{ is_numeric($value) ? number_format((float) $value, 0, ',', ' ') : $value }}</strong></td></tr>
    @endforeach
  </table>

  <table class="data">
    <thead><tr>@foreach ($r['columns'] as $c)<th>{{ $c }}</th>@endforeach</tr></thead>
    <tbody>
      @forelse ($r['rows'] as $row)
        <tr>@foreach ($row as $cell)<td>{{ is_float($cell) || is_int($cell) ? number_format((float) $cell, 0, ',', ' ') : $cell }}</td>@endforeach</tr>
      @empty
        <tr><td colspan="{{ count($r['columns']) }}" class="muted">Aucune donnée sur cette période.</td></tr>
      @endforelse
    </tbody>
  </table>
</body>
</html>
