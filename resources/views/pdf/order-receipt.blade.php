{{-- Reçu PDF d'une commande (mPDF : mise en page en tableaux, CSS simple). --}}
<style>
    body { font-family: dejavusans; font-size: 9.5pt; color: #10221f; }
    .muted { color: #6b7c79; }
    .label { font-size: 7.5pt; font-weight: bold; color: #6b7c79; text-transform: uppercase; letter-spacing: 0.5pt; padding-bottom: 1.5mm; }
    .brand { font-size: 17pt; font-weight: bold; color: #0b3d36; }
    .title { font-size: 13pt; font-weight: bold; text-transform: uppercase; }
    .tracking-box { background: #0b3d36; color: #ffffff; padding: 2.5mm 4mm; border-radius: 2mm; }
    .tracking { font-family: dejavusansmono; font-size: 14pt; font-weight: bold; color: #d9f06b; letter-spacing: 1pt; }
    .section { border-bottom: 0.25mm solid #e3e8e6; padding: 4mm 0; }
    table.items { width: 100%; border-collapse: collapse; margin-top: 5mm; }
    table.items th { font-size: 8pt; text-transform: uppercase; color: #6b7c79; text-align: left; border-bottom: 0.5mm solid #10221f; padding: 2mm 2mm; }
    table.items td { border-bottom: 0.25mm solid #e3e8e6; padding: 2.5mm 2mm; }
    .r, table.items th.r { text-align: right; }
    .total td { font-size: 12pt; font-weight: bold; border-top: 0.5mm solid #10221f; padding-top: 2mm; }
    .due-paid { background: #e2f3e5; color: #1e7b3a; }
    .due-pending { background: #fbf2b8; color: #7a5a00; }
</style>

{{-- En-tête --}}
<table width="100%" style="border-bottom: 0.7mm solid #0b3d36; padding-bottom: 4mm;">
    <tr>
        <td valign="top">
            <div class="brand">✚ {{ $brand }}</div>
            <div class="muted" style="font-size:8.5pt">{{ $tagline }}</div>
        </td>
        <td valign="top" align="right">
            <div class="title">{{ $paid ? 'Reçu de paiement' : 'Reçu de commande' }}</div>
            <div class="muted" style="font-size:8.5pt; padding-bottom:2mm">Émis le {{ $issued }}</div>
            <table class="tracking-box" align="right"><tr><td>
                <div style="font-size:7pt; color:#cfe0dc; text-transform:uppercase; letter-spacing:0.5pt">N° de suivi</div>
                <div class="tracking">{{ $tracking }}</div>
            </td></tr></table>
        </td>
    </tr>
</table>

{{-- Parties --}}
<table width="100%" class="section" style="margin-top:2mm">
    <tr>
        <td valign="top" width="36%">
            <div class="label">Pharmacie</div>
            @forelse ($shops as $shop)
                <div style="font-weight:bold">{{ $shop['name'] }}</div>
                @if ($shop['address'])<div class="muted">{{ $shop['address'] }}</div>@endif
                @if ($shop['phone'])<div class="muted">Tél. {{ $shop['phone'] }}</div>@endif
            @empty
                <div>—</div>
            @endforelse
        </td>
        <td valign="top" width="32%">
            <div class="label">Client</div>
            <div style="font-weight:bold">{{ $order->user?->name ?? '—' }}</div>
            @if ($order->user?->email)<div class="muted">{{ $order->user->email }}</div>@endif
        </td>
        <td valign="top" width="32%">
            <div class="label">Commande</div>
            <div>Passée le {{ $created }}</div>
            <div class="muted">Statut : {{ $status }}</div>
        </td>
    </tr>
</table>

{{-- Retrait ou livraison --}}
<div class="section">
    @if ($order->order_type === 'delivery')
        <div class="label">Livraison à domicile</div>
        <div>{{ $order->recipient_name }} · {{ $order->phone }}</div>
        <div>{{ $address }}@if ($order->address_details) <span class="muted">({{ $order->address_details }})</span>@endif</div>
        @if ($deliveryDate)<div class="muted">Prévue le {{ $deliveryDate }}</div>@endif
    @else
        <div class="label">Retrait en pharmacie</div>
        <div class="muted">À retirer au comptoir de la pharmacie, sur présentation de ce reçu ou du n° de suivi.</div>
    @endif
</div>

{{-- Lignes --}}
<table class="items">
    <thead>
        <tr>
            <th>Désignation</th>
            <th class="r" width="10%">Qté</th>
            <th class="r" width="20%">Prix unitaire</th>
            <th class="r" width="20%">Montant</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($items as $item)
            <tr>
                <td>{{ $item['name'] }}</td>
                <td class="r">{{ $item['quantity'] }}</td>
                <td class="r">{{ $item['price'] }}</td>
                <td class="r">{{ $item['total'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

{{-- Paiement et totaux --}}
<table width="100%" style="margin-top:5mm; page-break-inside: avoid;">
    <tr>
        <td valign="top" width="50%">
            <div class="label">Paiement</div>
            <div style="font-weight:bold">{{ $paymentMethod }}</div>
            <div style="color: {{ $paid ? '#1e7b3a' : '#6b7c79' }}">{{ $paymentStatus }}@if ($paidAt) le {{ $paidAt }}@endif</div>
        </td>
        <td valign="top" width="50%">
            <table width="100%" style="border-collapse: collapse;">
                <tr><td class="muted" style="padding:1mm 2mm">Articles</td><td class="r muted" style="padding:1mm 2mm">{{ $units }}</td></tr>
                @if ($discount)
                <tr><td class="muted" style="padding:1mm 2mm">Code promo {{ $promoCode }}</td><td class="r muted" style="padding:1mm 2mm">{{ $discount }}</td></tr>
                @endif
                <tr class="total"><td style="padding:2mm">Total</td><td class="r" style="padding:2mm">{{ $total }}</td></tr>
                <tr class="{{ $paid ? 'due-paid' : 'due-pending' }}">
                    <td style="padding:2mm; font-weight:bold">{{ $dueLabel }}</td>
                    <td class="r" style="padding:2mm; font-weight:bold">{{ $due }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

@if ($order->delivery_note)
    <div style="margin-top:5mm; background:#f4f6f5; padding:3mm 4mm; border-radius:2mm;">
        <div class="label">Informations</div>
        <div>{!! nl2br(e($order->delivery_note)) !!}</div>
    </div>
@endif

<div style="margin-top:10mm; text-align:center; font-size:8.5pt;" class="muted">
    Merci de votre confiance. Conservez ce reçu : son n° de suivi vous sera demandé lors du retrait ou de la livraison.
</div>
