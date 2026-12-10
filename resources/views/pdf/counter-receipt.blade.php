@php($f = fn ($n) => number_format((float) $n, 0, ',', ' '))
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
  body { font-family: dejavusans; font-size: 7.5pt; color: #000; }
  .c { text-align: center; }
  .r { text-align: right; }
  .muted { color: #444; }
  h1 { font-size: 11pt; margin: 0; }
  hr { border: 0; border-top: 0.2mm dashed #000; margin: 2mm 0; }
  table { width: 100%; border-collapse: collapse; }
  td { padding: 0.6mm 0; vertical-align: top; }
  .total td { font-size: 10pt; font-weight: bold; padding-top: 1.5mm; }
</style>
</head>
<body>
  <div class="c">
    <h1>{{ $sale->shop->name }}</h1>
    @if ($contact['address'])<div class="muted">{{ $contact['address'] }}</div>@endif
    @if ($contact['phone'])<div class="muted">Tél. {{ $contact['phone'] }}</div>@endif
  </div>
  <hr>
  <table>
    <tr><td>Reçu n° <strong>{{ $sale->number }}</strong></td><td class="r">{{ $sale->created_at->format('d/m/Y H:i') }}</td></tr>
    <tr><td colspan="2" class="muted">Vendeur : {{ $sale->seller_name }}</td></tr>
    @if ($sale->customer_name)<tr><td colspan="2" class="muted">Client : {{ $sale->customer_name }}</td></tr>@endif
  </table>
  <hr>
  <table>
    @foreach ($sale->items as $item)
      <tr><td colspan="2">{{ $item->name }}</td></tr>
      <tr><td class="muted">{{ $item->quantity }} × {{ $f($item->unit_price) }}</td><td class="r">{{ $f($item->line_total) }}</td></tr>
    @endforeach
  </table>
  <hr>
  <table>
    <tr class="total"><td>TOTAL</td><td class="r">{{ $f($sale->total) }} FCFA</td></tr>
    <tr><td>Paiement</td><td class="r">{{ $method }}</td></tr>
    @if ($sale->payment_method === 'cash' && $sale->amount_received !== null)
      <tr><td>Reçu</td><td class="r">{{ $f($sale->amount_received) }} FCFA</td></tr>
      <tr><td>Rendu</td><td class="r">{{ $f($sale->change_given) }} FCFA</td></tr>
    @endif
    @if ($sale->payment_reference)<tr><td>Référence</td><td class="r">{{ $sale->payment_reference }}</td></tr>@endif
    <tr><td>Articles</td><td class="r">{{ $sale->items_count }}</td></tr>
  </table>
  @if ($sale->status === 'cancelled')
    <hr><div class="c"><strong>VENTE ANNULÉE</strong><br>{{ $sale->cancelled_at?->format('d/m/Y H:i') }} · {{ $sale->cancel_reason }}</div>
  @endif
  <hr>
  <div class="c muted">Merci de votre visite.<br>Conservez ce reçu.<br>{{ $brand }}@if ($legal)<br>{{ $legal }}@endif</div>
</body>
</html>
