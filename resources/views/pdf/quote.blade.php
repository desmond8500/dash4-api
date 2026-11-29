@php $theme = \App\Support\PdfTheme::for($quote->isGrouped() ? 'grouped_quote' : 'quote'); @endphp
@php
    /** Montant en F CFA : « 1 250 000 » (sans décimales). */
    $money = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');
    $symbol = ['XOF' => 'F CFA', 'EUR' => '€', 'USD' => '$'][$currency] ?? $currency;
    $date = fn ($d) => $d?->format('d/m/Y');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>{{ $quote->number }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => $neutral ? null : $quote->bankAccount, 'neutral' => $neutral])

<table class="doc-parties"><tr>
    <td style="width:58%">
        <div><span class="label">Client :</span> {{ $quote->clientDisplayName() }}</div>
        @if ($quote->client?->address)<div class="muted pre" style="font-size:9.5px">{{ $quote->client->address }}</div>@endif
        @if ($quote->client?->phones->first() || $quote->client?->emails->first())
            <div class="muted" style="font-size:9.5px">{{ $quote->client?->phones->first()?->number }}@if ($quote->client?->phones->first() && $quote->client?->emails->first()) · @endif{{ $quote->client?->emails->first()?->address }}</div>
        @endif
        @if ($quote->project)<div style="margin-top:1mm"><span class="label">Projet :</span> {{ $quote->project->name }}</div>@endif
    </td>
    <td class="doc-title">
        <div class="type">{{ $quote->isGrouped() ? 'Devis groupé' : 'Devis' }}</div>
        <div class="number">#{{ $quote->number }}</div>
        <div class="date">Émis le : {{ $date($quote->issued_at) }}</div>
        @if ($quote->valid_until)<div class="date">Valable jusqu'au : {{ $date($quote->valid_until) }}</div>@endif
    </td>
</tr></table>

@if ($quote->title)
<div style="margin-top:4mm"><div class="label">Description</div><div style="font-size:11px">{{ $quote->title }}</div></div>
@endif

@if ($quote->introduction)<div class="md" style="margin-top:5mm">@markdown($quote->introduction)</div>@endif

<table class="lines">
    <thead><tr>
        <th>Désignation</th>
        <th class="center" style="width:12%">Quantité</th>
        <th class="center" style="width:15%">Prix</th>
        <th class="center" style="width:16%">Total</th>
    </tr></thead>
    @foreach ($quote->sections as $section)
        <tbody>
        <tr class="section"><td colspan="4">{{ $section->title }}</td></tr>
        @foreach ($section->lines as $line)
            <tr @class(['zero' => $line->quantity == 0 || $line->unit_price == 0])>
                <td>
                    <div class="pre designation">{{ $line->designation }}</div>
                    @if ($line->reference)<div class="ref pre">{{ $line->reference }}</div>@endif
                </td>
                <td class="center">{{ $qty($line->quantity) }}@if ($line->unit) {{ $line->unit }}@endif</td>
                <td class="num">{{ $money($line->unit_price) }}</td>
                <td class="num">{{ $money($line->line_total) }}</td>
            </tr>
        @endforeach
        <tr class="subtotal"><td colspan="3">Sous-total</td><td class="num right">{{ $money($section->lines->sum('line_total')) }} {{ $symbol }}</td></tr>
        </tbody>
    @endforeach
</table>

<table class="bottom avoid-break"><tr>
    <td class="sign-cell" style="width:56%">@include('pdf.partials.signature')</td>
    <td>
        <table class="totals">
            <tr><td>TOTAL HT</td><td class="num">{{ $money($quote->subtotal) }} {{ $symbol }}</td></tr>
            @if ($quote->discount_amount > 0)
                <tr class="light"><td>Remise ({{ rtrim(rtrim(number_format($quote->discount_rate, 2, ',', ''), '0'), ',') }} %)</td><td class="num">− {{ $money($quote->discount_amount) }} {{ $symbol }}</td></tr>
                <tr class="light"><td>Net HT</td><td class="num">{{ $money($quote->subtotal - $quote->discount_amount) }} {{ $symbol }}</td></tr>
            @endif
            @if ($quote->tax_mode->value === 'vat')
                <tr><td>TVA ({{ rtrim(rtrim(number_format($quote->vat_rate, 2, ',', ''), '0'), ',') }} %)</td><td class="num">{{ $money($quote->tax_amount) }} {{ $symbol }}</td></tr>
                <tr class="grand"><td>TOTAL TTC</td><td class="num">{{ $money($quote->total) }} {{ $symbol }}</td></tr>
            @elseif ($quote->tax_mode->value === 'brs')
                <tr><td>Retenue BRS ({{ rtrim(rtrim(number_format($quote->brs_rate, 2, ',', ''), '0'), ',') }} %)</td><td class="num">− {{ $money($quote->tax_amount) }} {{ $symbol }}</td></tr>
                <tr class="grand"><td>NET À PAYER</td><td class="num">{{ $money($quote->total) }} {{ $symbol }}</td></tr>
            @else
                <tr class="grand"><td>TOTAL</td><td class="num">{{ $money($quote->total) }} {{ $symbol }}</td></tr>
            @endif
        </table>
    </td>
</tr></table>

@if ($quote->deposits->isNotEmpty())
<div class="avoid-break" style="margin-top:5mm">
    <div class="label" style="color:{{ $theme['main'] }}">Acomptes</div>
    <table class="lines" style="margin-top:2mm">
        <thead><tr><th>Libellé</th><th style="width:20%">Échéance</th><th style="width:15%">État</th><th class="num" style="width:20%">Montant</th></tr></thead>
        @foreach ($quote->deposits as $deposit)
            <tr>
                <td>{{ $deposit->label }}@if ($deposit->description)<div class="ref">{{ $deposit->description }}</div>@endif</td>
                <td>{{ $date($deposit->due_date) ?: '—' }}</td>
                <td>{{ $deposit->is_paid ? 'Reçu le '.$date($deposit->paid_at) : 'À régler' }}</td>
                <td class="num right">{{ $money($deposit->amount) }} {{ $symbol }}</td>
            </tr>
        @endforeach
        @php $paid = $quote->deposits->where('is_paid', true)->sum('amount'); @endphp
        @if ($paid > 0)
            <tr class="subtotal"><td colspan="3">Reste à payer</td><td class="num right">{{ $money($quote->total - $paid) }} {{ $symbol }}</td></tr>
        @endif
    </table>
</div>
@endif

@if ($quote->isGrouped() && $quote->groupedQuotes->isNotEmpty())
{{-- Devis groupé : récapitulatif des devis regroupés, puis le détail de chacun --}}
<div style="margin-top:6mm">
    <div class="label" style="color:{{ $theme['main'] }}">Devis regroupés ({{ $quote->groupedQuotes->count() }})</div>
    <table class="lines" style="margin-top:2mm">
        <thead><tr>
            <th style="width:17%">N°</th><th class="center" style="width:13%">Date</th><th>Objet</th><th class="center" style="width:18%">Montant HT</th>
        </tr></thead>
        <tbody>
        @foreach ($quote->groupedQuotes as $grouped)
            <tr>
                <td>{{ $grouped->number }}</td>
                <td class="center">{{ $date($grouped->issued_at) }}</td>
                <td>{{ $grouped->title }}@if ($grouped->project)<div class="ref">Projet {{ $grouped->project->name }}</div>@endif</td>
                <td class="num right">{{ $money($grouped->subtotal - $grouped->discount_amount) }} {{ $symbol }}</td>
            </tr>
        @endforeach
        <tr class="subtotal"><td colspan="3">Total HT des devis regroupés</td><td class="num right">{{ $money($quote->groupedQuotes->sum(fn ($g) => $g->subtotal - $g->discount_amount)) }} {{ $symbol }}</td></tr>
        </tbody>
    </table>

    @foreach ($quote->groupedQuotes as $grouped)
    <div style="margin-top:4mm">
        <div class="label">Détail du devis {{ $grouped->number }} — {{ $grouped->title }}</div>
        <table class="lines" style="margin-top:1.5mm; font-size:9px">
            <thead><tr>
                <th>Désignation</th><th class="center" style="width:12%">Quantité</th><th class="center" style="width:15%">Prix</th><th class="center" style="width:16%">Total</th>
            </tr></thead>
            @foreach ($grouped->sections as $section)
                <tbody>
                <tr class="section"><td colspan="4">{{ $section->title }}</td></tr>
                @foreach ($section->lines as $line)
                    <tr>
                        <td><div class="pre designation">{{ $line->designation }}</div>@if ($line->reference)<div class="ref pre">{{ $line->reference }}</div>@endif</td>
                        <td class="center">{{ $qty($line->quantity) }}@if ($line->unit) {{ $line->unit }}@endif</td>
                        <td class="num">{{ $money($line->unit_price) }}</td>
                        <td class="num">{{ $money($line->line_total) }}</td>
                    </tr>
                @endforeach
                </tbody>
            @endforeach
            <tbody>
            @if ($grouped->discount_amount > 0)
                <tr class="subtotal"><td colspan="3">Remise</td><td class="num right">− {{ $money($grouped->discount_amount) }} {{ $symbol }}</td></tr>
            @endif
            <tr class="subtotal"><td colspan="3">Total HT du devis {{ $grouped->number }}</td><td class="num right">{{ $money($grouped->subtotal - $grouped->discount_amount) }} {{ $symbol }}</td></tr>
            </tbody>
        </table>
    </div>
    @endforeach
</div>
@endif

@if ($quote->documents->isNotEmpty())
{{-- Documents joints au devis (bon de commande, plans, fiches techniques…) listés sous le devis --}}
<div class="avoid-break" style="margin-top:5mm">
    <div class="label" style="color:{{ $theme['main'] }}">Documents joints</div>
    <table class="lines" style="margin-top:2mm">
        <thead><tr><th class="center" style="width:7%">N°</th><th>Document</th><th class="center" style="width:12%">Type</th><th class="center" style="width:16%">Ajouté le</th></tr></thead>
        <tbody>
        @foreach ($quote->documents as $document)
            <tr>
                <td class="center">{{ $loop->iteration }}</td>
                <td>{{ $document->name }}</td>
                <td class="center">{{ strtoupper(pathinfo($document->path, PATHINFO_EXTENSION) ?: '—') }}</td>
                <td class="center">{{ $date($document->created_at) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif

@if ($quote->payment_terms)<div class="avoid-break" style="margin-top:5mm"><strong>Modalités de paiement</strong><div class="md">@markdown($quote->payment_terms)</div></div>@endif

<div class="avoid-break" style="margin-top:8mm">
    <table><tr>
        <td style="width:50%"></td>
        <td class="box" style="height:25mm; vertical-align:top">
            <strong>Bon pour accord</strong> — date, nom, signature et cachet du client
        </td>
    </tr></table>
</div>

@if ($company->terms && ! $neutral)<div style="page-break-before: always"><strong>Conditions générales</strong><div class="pre" style="font-size:8.5px">{{ $company->terms }}</div></div>@endif
@include('pdf.partials.tracking')
</body>
</html>
