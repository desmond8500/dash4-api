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

@include('pdf.partials.invoice_body')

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
