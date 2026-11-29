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

@include('pdf.partials.quote_head', ['q' => $quote, 'typeLabel' => $quote->isGrouped() ? 'Devis groupé' : 'Devis'])

@if ($quote->isGrouped())
    {{-- Devis groupé, première page : seulement la liste des devis regroupés (et les autres lignes du devis groupé) --}}
    @php $otherLines = $quote->sections->flatMap->lines->whereNull('source_quote_id'); @endphp
    <table class="lines">
        <thead><tr>
            <th class="center" style="width:6%">N°</th>
            <th style="width:17%">Devis</th>
            <th class="center" style="width:13%">Date</th>
            <th>Objet</th>
            <th class="center" style="width:18%">Montant HT</th>
        </tr></thead>
        <tbody>
        @forelse ($quote->groupedQuotes as $grouped)
            <tr>
                <td class="center">{{ $loop->iteration }}</td>
                <td class="designation">{{ $grouped->number }}</td>
                <td class="center">{{ $date($grouped->issued_at) }}</td>
                <td>{{ $grouped->title }}@if ($grouped->project)<div class="ref">Projet {{ $grouped->project->name }}</div>@endif</td>
                <td class="num right">{{ $money($grouped->subtotal - $grouped->discount_amount) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="center muted">Aucun devis regroupé.</td></tr>
        @endforelse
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
    @include('pdf.partials.quote_lines', ['q' => $quote])
@endif

@include('pdf.partials.quote_totals', ['q' => $quote])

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

@if ($quote->isGrouped())
    @foreach ($quote->groupedQuotes as $grouped)
    <div style="page-break-before: always">
        @include('pdf.partials.quote_head', ['q' => $grouped, 'typeLabel' => 'Devis'])
        @include('pdf.partials.quote_lines', ['q' => $grouped])
        @include('pdf.partials.quote_totals', ['q' => $grouped])
    </div>
    @endforeach
@endif

@if (! empty($proposal))
<div style="page-break-before: always">@include('pdf.partials.proposal_body', $proposal)</div>
@endif

@if ($company->terms && ! $neutral)<div style="page-break-before: always"><strong>Conditions générales</strong><div class="pre" style="font-size:8.5px">{{ $company->terms }}</div></div>@endif
@include('pdf.partials.tracking')
</body>
</html>
