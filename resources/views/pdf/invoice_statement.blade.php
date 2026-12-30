@php $theme = \App\Support\PdfTheme::for('statement'); @endphp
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
<title>{{ $statement->number }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => $bank])

<table class="doc-parties"><tr>
    <td style="width:58%">
        <div><span class="label">Client :</span> {{ $statement->client?->name }}</div>
        @if ($statement->client?->address)<div class="muted pre" style="font-size:9.5px">{{ $statement->client->address }}</div>@endif
        <div style="margin-top:1mm"><span class="label">Factures :</span> {{ $statement->invoices->count() }}</div>
    </td>
    <td class="doc-title">
        <div class="type">Relevé</div>
        <div class="number">#{{ $statement->number }}</div>
        <div class="date">Établi le : {{ $date($statement->issued_at) }}</div>
    </td>
</tr></table>

<div style="margin-top:4mm"><div class="label">Description</div><div style="font-size:11px">{{ $statement->title }}</div></div>
@if ($statement->notes)<div class="md" style="margin-top:5mm">@markdown($statement->notes)</div>@endif

<table class="lines">
    <thead><tr>
        <th style="width:16%">Facture</th>
        <th class="center" style="width:11%">Date</th>
        <th class="center" style="width:11%">Échéance</th>
        <th>Objet</th>
        <th class="center" style="width:13%">Total</th>
        <th class="center" style="width:13%">Réglé</th>
        <th class="center" style="width:14%">Reste</th>
    </tr></thead>
    <tbody>
    @foreach ($statement->invoices as $row)
        @php $cancelled = $row->status->value === 'cancelled'; @endphp
        <tr>
            <td class="designation">{{ $row->number }}</td>
            <td class="center">{{ $date($row->issued_at) }}</td>
            <td class="center">{{ $date($row->due_at) }}</td>
            <td>{{ $row->title }}@if ($row->project)<div class="ref">Projet {{ $row->project->name }}</div>@endif @if ($cancelled)<div class="ref">Facture annulée</div>@endif</td>
            <td class="num right">{{ $cancelled ? '—' : $money($row->total) }}</td>
            <td class="num right">{{ $cancelled ? '—' : $money($row->paid_amount + $row->credited_amount) }}@if (! $cancelled && $row->depositPayments->isNotEmpty())<div class="ref">dont acompte {{ $money($row->depositPayments->sum('amount')) }}</div>@endif</td>
            <td class="num right">{{ $cancelled ? '—' : $money($row->remainingAmount()) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="bottom avoid-break"><tr>
    <td class="sign-cell" style="width:56%">@include('pdf.partials.signature')</td>
    <td>
        <table class="totals">
            <tr><td>TOTAL DES FACTURES</td><td class="num">{{ $money($totals['total']) }} {{ $symbol }}</td></tr>
            @if ($totals['credited'] > 0)<tr class="light"><td>Avoirs</td><td class="num">− {{ $money($totals['credited']) }} {{ $symbol }}</td></tr>@endif
            @if ($totals['deposits'] > 0)<tr class="light"><td>Acomptes déjà payés</td><td class="num">− {{ $money($totals['deposits']) }} {{ $symbol }}</td></tr>@endif
            @if ($totals['paid'] > $totals['deposits'])<tr class="light"><td>Déjà réglé</td><td class="num">− {{ $money($totals['paid'] - $totals['deposits']) }} {{ $symbol }}</td></tr>@endif
            <tr class="grand"><td>RESTE À PAYER</td><td class="num">{{ $money($totals['remaining']) }} {{ $symbol }}</td></tr>
        </table>
    </td>
</tr></table>
<p class="muted" style="font-size:9.5px;margin-top:4mm">Ce relevé récapitule des factures déjà émises : il ne les remplace pas et ne s'y ajoute pas.</p>

{{-- Détail : chaque facture sur ses pages, comme l'original --}}
@foreach ($details as $detail)
<div style="page-break-before: always">
    @include('pdf.partials.invoice_body', [...$detail, 'theme' => \App\Support\PdfTheme::for('invoice'), 'withoutTotal' => false])
</div>
@endforeach
</body>
</html>
