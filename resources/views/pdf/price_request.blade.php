@php $theme = \App\Support\PdfTheme::for('price_request'); @endphp
@php
    $money = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');
    $symbol = ['XOF' => 'F CFA', 'EUR' => '€', 'USD' => '$'][$currency] ?? $currency;
    $date = fn ($d) => $d?->format('d/m/Y');
    $rate = fn ($v) => rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>{{ $purchase->price_request_number ?? $purchase->number }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    .watermark { position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 72px; color: rgba(220, 38, 38, 0.12); transform: rotate(-30deg); }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null])
@if ($purchase->status->value === 'cancelled')<div class="watermark">ANNULÉ</div>@endif

<table class="meta"><tr>
    <td style="width:55%">
        <h1>Demande de prix</h1>
        <div><strong>N° {{ $purchase->price_request_number ?? $purchase->number }}</strong> · {{ $date($purchase->price_requested_at ?? $purchase->created_at) }}</div>
        @if ($purchase->title)<div><strong>Objet :</strong> {{ $purchase->title }}</div>@endif
        @if ($purchase->project)<div class="muted">Projet : {{ $purchase->project->name }}</div>@endif
        @if ($purchase->expected_at)<div class="muted">Livraison souhaitée le {{ $date($purchase->expected_at) }}</div>@endif
    </td>
    <td>
        <div class="box">
            <strong>{{ $purchase->provider?->name }}</strong><br>
            @if ($purchase->provider?->contact_name){{ $purchase->provider->contact_name }}<br>@endif
            @if ($purchase->provider?->address)<span class="pre">{{ $purchase->provider->address }}</span><br>@endif
            @if ($purchase->provider?->phone){{ $purchase->provider->phone }}<br>@endif
            @if ($purchase->provider?->email){{ $purchase->provider->email }}@endif
        </div>
    </td>
</tr></table>

<p>Merci de nous indiquer vos meilleurs prix unitaires et vos délais de livraison pour les articles suivants.</p>

<table class="lines">
    <thead><tr>
        <th>Désignation</th>
        <th style="width:20%">Référence</th>
        <th class="center" style="width:12%">Quantité</th>
        <th class="num" style="width:17%">Prix unitaire</th>
        <th class="num" style="width:16%">Délai</th>
    </tr></thead>
    <tbody>
    @foreach ($purchase->lines as $line)
        <tr>
            <td class="pre">{{ $line->designation }}</td>
            <td class="ref pre">{{ $line->reference }}</td>
            <td class="center">{{ $qty($line->quantity) }}@if ($line->unit) {{ $line->unit }}@endif</td>
            <td class="num"></td>
            <td class="num"></td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="bottom avoid-break"><tr>
    <td class="sign-cell" style="width:56%">@include('pdf.partials.signature')</td>
    <td class="muted">@if ($purchase->tax_mode->value === 'vat')Prix hors taxes, TVA ({{ $rate($purchase->vat_rate) }} %) en sus.@else Prix toutes taxes comprises.@endif</td>
</tr></table>
</body>
</html>
