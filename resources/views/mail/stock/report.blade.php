@php($md = fn ($v) => \App\Support\MarkdownText::escape($v))
<x-mail::message>
# État du stock — {{ $md($shopName) }}

Voici les mouvements de stock du **{{ $from }}** au **{{ $to }}**.

## Produits dont le stock a baissé

<x-mail::table>
| Produit | Stock de départ | Sorties | Entrées | Stock actuel | État |
|:--------|:---------------:|:-------:|:-------:|:------------:|:-----|
@foreach ($lines as $line)
| {{ $md($line['name']) }} | {{ $line['start'] }} | −{{ $line['out'] }} | {{ $line['in'] ? '+' . $line['in'] : '—' }} | **{{ $line['current'] }}** | {{ $line['state'] === 'Rupture' ? '🔴' : ($line['state'] === 'Stock faible' ? '🟠' : '🟢') }} {{ $line['state'] }} |
@endforeach
</x-mail::table>

@if (count($watch) > 0)
## À réapprovisionner

<x-mail::table>
| Produit | Stock | État |
|:--------|:-----:|:-----|
@foreach ($watch as $item)
| {{ $md($item['name']) }} | {{ $item['current'] }} | {{ $item['state'] === 'Rupture' ? '🔴' : '🟠' }} {{ $item['state'] }} |
@endforeach
</x-mail::table>
@else
Aucun produit en rupture ni en stock faible. 👍
@endif

<x-mail::button :url="$url">
Mettre à jour mon stock
</x-mail::button>

Un stock à jour, c'est plus de réservations de vos clients.<br>
{{ config('app.name') }}
</x-mail::message>
