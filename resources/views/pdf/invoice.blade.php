@php $theme = \App\Support\PdfTheme::for($invoice->quote_deposit_id ? 'deposit' : 'invoice'); @endphp
@php
    $money = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');
    $symbol = ['XOF' => 'F CFA', 'EUR' => '€', 'USD' => '$'][$currency] ?? $currency;
    $date = fn ($d) => $d?->format('d/m/Y');
    $rate = fn ($v) => rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    $draft = $invoice->status->value === 'draft';
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>{{ $invoice->number ?? 'Brouillon' }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    .watermark { position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 72px; color: rgba(220, 38, 38, 0.12); transform: rotate(-30deg); }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => $invoice->bankAccount])
@if ($draft)<div class="watermark">BROUILLON</div>@endif
@if ($invoice->status->value === 'cancelled')<div class="watermark">ANNULÉE</div>@endif

<table class="doc-parties"><tr>
    <td style="width:58%">
        <div><span class="label">Client :</span> {{ $invoice->client?->name }}</div>
        @if ($invoice->client?->address)<div class="muted pre" style="font-size:9.5px">{{ $invoice->client->address }}</div>@endif
        @if ($invoice->client?->phones->first() || $invoice->client?->emails->first())
            <div class="muted" style="font-size:9.5px">{{ $invoice->client?->phones->first()?->number }}@if ($invoice->client?->phones->first() && $invoice->client?->emails->first()) · @endif{{ $invoice->client?->emails->first()?->address }}</div>
        @endif
        @if ($invoice->project)<div style="margin-top:1mm"><span class="label">Projet :</span> {{ $invoice->project->name }}</div>@endif
        @if (! $invoice->quote_id && ! empty($groupedRows))<div><span class="label">Devis :</span> {{ count($groupedRows) }} devis regroupés</div>@endif
        @if ($invoice->quote)<div><span class="label">Devis :</span> {{ $invoice->quote->number }}</div>@endif
    </td>
    <td class="doc-title">
        <div class="type">{{ $invoice->quote_deposit_id ? "Facture d'acompte" : 'Facture' }}</div>
        <div class="number">#{{ $invoice->number ?? 'brouillon' }}</div>
        <div class="date">Émise le : {{ $date($invoice->issued_at) ?? '—' }}</div>
        @if ($invoice->due_at)<div class="date">À régler avant le : {{ $date($invoice->due_at) }}</div>@endif
    </td>
</tr></table>

@if ($invoice->title)
<div style="margin-top:4mm"><div class="label">Description</div><div style="font-size:11px">{{ $invoice->title }}</div></div>
@endif

@if ($invoice->introduction)<div class="md" style="margin-top:5mm">@markdown($invoice->introduction)</div>@endif

@if (! empty($groupedRows))
    {{-- Facture d'un devis groupé : la liste des devis, comme la première page du devis groupé --}}
    <table class="lines">
        <thead><tr>
            <th class="center" style="width:6%">N°</th>
            <th style="width:17%">Devis</th>
            <th class="center" style="width:13%">Date</th>
            <th>Objet</th>
            <th class="center" style="width:18%">Montant HT</th>
        </tr></thead>
        <tbody>
        @foreach ($groupedRows as $row)
            <tr>
                <td class="center">{{ $loop->iteration }}</td>
                <td class="designation">{{ $row['quote']->number }}</td>
                <td class="center">{{ $date($row['quote']->issued_at) }}</td>
                <td>{{ $row['quote']->title }}@if ($row['quote']->project)<div class="ref">Projet {{ $row['quote']->project->name }}</div>@endif @if (! empty($row['note']))<div class="ref">{{ $row['note'] }}</div>@endif</td>
                <td class="num right">{{ $money($row['line']->line_total) }}</td>
            </tr>
        @endforeach
        @if ($otherLines->isNotEmpty())
            <tr class="section"><td colspan="5">Autres prestations</td></tr>
            @foreach ($otherLines as $line)
                <tr>
                    <td></td>
                    <td colspan="3"><div class="pre designation">{{ $line->designation }}</div>@if ($line->reference)<div class="ref pre">{{ $line->reference }}</div>@endif
                        <div class="ref">{{ $qty($line->quantity) }}@if ($line->unit) {{ $line->unit }}@endif × {{ $money($line->unit_price) }}</div></td>
                    <td class="num right">{{ $money($line->line_total) }}</td>
                </tr>
            @endforeach
        @endif
        </tbody>
    </table>
@else
<table class="lines">
    <thead><tr>
        <th>Désignation</th>
        <th class="center" style="width:12%">Quantité</th>
        <th class="center" style="width:15%">Prix</th>
        <th class="center" style="width:16%">Total</th>
    </tr></thead>
    <tbody>
    @foreach ($invoice->lines as $line)
        <tr>
            <td><div class="pre designation">{{ $line->designation }}</div>@if ($line->reference)<div class="ref pre">{{ $line->reference }}</div>@endif</td>
            <td class="center">{{ $qty($line->quantity) }}@if ($line->unit) {{ $line->unit }}@endif</td>
            <td class="num">{{ $money($line->unit_price) }}</td>
            <td class="num">{{ $money($line->line_total) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif

<table class="bottom avoid-break"><tr>
    <td class="sign-cell" style="width:56%">@include('pdf.partials.signature')</td>
    <td>
        @if (empty($withoutTotal))
        <table class="totals">
            <tr><td>TOTAL HT</td><td class="num">{{ $money($invoice->subtotal) }} {{ $symbol }}</td></tr>
            @if ($invoice->tax_mode->value === 'vat')
                <tr><td>TVA ({{ $rate($invoice->vat_rate) }} %)</td><td class="num">{{ $money($invoice->tax_amount) }} {{ $symbol }}</td></tr>
                <tr class="grand"><td>TOTAL TTC</td><td class="num">{{ $money($invoice->total) }} {{ $symbol }}</td></tr>
            @elseif ($invoice->tax_mode->value === 'brs')
                <tr><td>Retenue BRS ({{ $rate($invoice->brs_rate) }} %)</td><td class="num">− {{ $money($invoice->tax_amount) }} {{ $symbol }}</td></tr>
                <tr class="grand"><td>NET À PAYER</td><td class="num">{{ $money($invoice->total) }} {{ $symbol }}</td></tr>
            @else
                <tr class="grand"><td>TOTAL</td><td class="num">{{ $money($invoice->total) }} {{ $symbol }}</td></tr>
            @endif
            @if ($invoice->credited_amount > 0)
                <tr class="light"><td>Avoir(s) {{ $invoice->creditNotes->pluck('number')->implode(', ') }}</td><td class="num">− {{ $money($invoice->credited_amount) }} {{ $symbol }}</td></tr>
            @endif
            @if ($invoice->paid_amount > 0 || $invoice->credited_amount > 0)
                @if ($invoice->paid_amount > 0)<tr class="light"><td>Déjà réglé</td><td class="num">− {{ $money($invoice->paid_amount) }} {{ $symbol }}</td></tr>@endif
                <tr><td>RESTE À PAYER</td><td class="num"><strong>{{ $money($invoice->remainingAmount()) }} {{ $symbol }}</strong></td></tr>
            @endif
        </table>
        @endif
    </td>
</tr></table>

@if ($invoice->status->value === 'paid')<p class="badge-paid" style="margin-top:4mm">Facture acquittée le {{ $date($invoice->paid_at) }}.</p>@endif

@if ($invoice->payments->isNotEmpty())
<div class="avoid-break" style="margin-top:5mm">
    <div class="label" style="color:{{ $theme['main'] }}">Paiements reçus</div>
    <table class="lines" style="margin-top:2mm">
        <thead><tr><th style="width:18%">Date</th><th>Mode</th><th>Référence</th><th class="num" style="width:20%">Montant</th></tr></thead>
        @foreach ($invoice->payments as $payment)
            <tr><td>{{ $date($payment->paid_at) }}</td><td>{{ $payment->method->label() }}</td><td>{{ $payment->reference }}</td><td class="num right">{{ $money($payment->amount) }} {{ $symbol }}</td></tr>
        @endforeach
    </table>
</div>
@endif

@if ($invoice->payment_terms)<div class="avoid-break" style="margin-top:5mm"><strong>Modalités de paiement</strong><div class="md">@markdown($invoice->payment_terms)</div></div>@endif

{{-- Facture d'un devis groupé : chaque devis regroupé sur ses pages, sous le titre et le numéro de la facture --}}
@foreach ($groupedQuotes ?? [] as $grouped)
<div style="page-break-before: always">
    @include('pdf.partials.quote_head', ['q' => $grouped, 'typeLabel' => $invoice->quote_deposit_id ? "Facture d'acompte" : 'Facture', 'invoice' => $invoice])
    @include('pdf.partials.quote_lines', ['q' => $grouped])
    @include('pdf.partials.quote_totals', ['q' => $grouped])
</div>
@endforeach

{{-- Option « avec proposition technique » : celle du devis facturé (de chaque devis d'un devis groupé) --}}
@foreach ($proposals ?? [] as $proposal)
<div style="page-break-before: always">@include('pdf.partials.proposal_body', $proposal)</div>
@endforeach
@include('pdf.partials.tracking')
</body>
</html>
