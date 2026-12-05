<x-mail::message>
@if ($audience === 'client')
# Merci pour votre commande, {{ \App\Support\MarkdownText::escape($recipient->name) }} !

Votre commande **#{{ $order->id }}** a bien été enregistrée.
@elseif ($audience === 'vendeur')
# Nouvelle commande de vos produits

**{{ \App\Support\MarkdownText::escape($order->user?->name) }}** vient de commander vos produits (commande **#{{ $order->id }}**).
@else
# Nouvelle commande

**{{ \App\Support\MarkdownText::escape($order->user?->name) }}** vient de passer la commande **#{{ $order->id }}**.
@endif

<x-mail::table>
| Produit | Qté | Prix unitaire | Sous-total |
|:--------|:---:|--------------:|-----------:|
@foreach ($items as $item)
| {{ \App\Support\MarkdownText::escape($item->product?->name ?? 'Produit supprimé') }} | {{ $item->quantity }} | {{ number_format($item->price, 0, ',', ' ') }} | {{ number_format($item->price * $item->quantity, 0, ',', ' ') }} |
@endforeach
| **Total** | | | **{{ number_format($total, 0, ',', ' ') }}** |
</x-mail::table>

@if ($order->order_type === 'delivery')
**Livraison**
{{ \App\Support\MarkdownText::escape($order->recipient_name) }} — {{ \App\Support\MarkdownText::escape($order->phone) }}<br>
{{ \App\Support\MarkdownText::escape($order->address) }}, {{ \App\Support\MarkdownText::escape($order->neighborhood) }}, {{ \App\Support\MarkdownText::escape($order->city) }}<br>
@if ($order->delivery_date)
Prévue le {{ $order->delivery_date->format('d/m/Y') }}@if ($order->delivery_time) ({{ \App\Support\MarkdownText::escape($order->delivery_time) }})@endif
@endif
@else
**Type :** achat sans livraison
@endif

<x-mail::button :url="$url">
Voir la commande
</x-mail::button>

À bientôt,<br>
{{ config('app.name') }}
@if ($trackingUrl ?? null)

<img src="{{ $trackingUrl }}" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">
@endif
</x-mail::message>
