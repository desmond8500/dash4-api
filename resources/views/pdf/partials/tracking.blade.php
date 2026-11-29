{{-- Page de suivi en noir et blanc, en fin de devis, d'acompte ou de facture, tenue sur une seule page :
     le document complet en résumé (client, lignes par section, totaux), puis le tableau à cocher
     « Déposé » / « Payé » (case cochée et date quand l'information est connue, sinon à remplir à la main)
     et les observations. La taille du texte se réduit avec le nombre de lignes pour tout garder sur la page.
     Données préparées par QuotePdf::quoteTracking() / invoiceTracking(). --}}
@if (! empty($tracking))
@php
    $tMoney = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $tQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');
    $tSymbol = ['XOF' => 'F CFA', 'EUR' => '€', 'USD' => '$'][$currency] ?? $currency;
    $tCheck = fn ($done, $at) => $done
        ? '<span class="bw-box">&#x2612;</span> '.($at ? e($at->format('d/m/Y')) : '___ / ___ / ______')
        : '<span class="bw-box">&#x2610;</span> ___ / ___ / ______';
    $tSections = $tracking['sections'] ?? [];
    $tCount = collect($tSections)->sum(fn ($s) => count($s['lines']) + ($s['title'] ? 1 : 0) + ($s['subtotal'] !== null ? 1 : 0));
    [$tFont, $tPad] = match (true) {
        $tCount <= 15 => [9, 1.4],
        $tCount <= 30 => [7.5, 0.9],
        $tCount <= 50 => [6.5, 0.5],
        default => [5.5, 0.3],
    };
@endphp
<style>
    .bw, .bw td, .bw th, .bw div, .bw span, .bw strong { color: #000 !important; background: #fff !important; }
    .bw { page-break-before: always; font-size: {{ $tFont + 1 }}px; }
    .bw h2 { font-size: 14px; margin: 0; text-transform: uppercase; letter-spacing: .5px; }
    .bw .head td { padding: 0; vertical-align: top; }
    .bw .recap { margin-top: 2mm; border: 1px solid #000; }
    .bw .recap th { border: 1px solid #000; padding: {{ $tPad }}mm 1.5mm; font-size: {{ $tFont }}px; text-align: left; }
    .bw .recap td { border: 1px solid #000; padding: {{ $tPad }}mm 1.5mm; font-size: {{ $tFont }}px; vertical-align: top; }
    .bw .recap .sec td { font-weight: bold; text-align: center; text-transform: uppercase; }
    .bw .recap .sub td { font-weight: bold; }
    .bw .sum { width: 45%; margin: 1.5mm 0 0 auto; }
    .bw .sum td { padding: 0.6mm 1.5mm; font-size: {{ $tFont + 0.5 }}px; border-bottom: 1px solid #000; }
    .bw .sum .grand td { font-weight: bold; border-bottom: 2px solid #000; }
    .bw .todo { margin-top: 4mm; border: 1.5px solid #000; }
    .bw .todo th { border: 1px solid #000; padding: 1.5mm 2mm; font-size: 9px; text-align: left; text-transform: uppercase; }
    .bw .todo td { border: 1px solid #000; padding: 2.2mm 2mm; font-size: 9.5px; vertical-align: middle; }
    .bw .bw-box { font-size: 13px; }
    .bw .notes td { border-bottom: 1px solid #000; height: 7mm; }
</style>
<div class="bw">
    <table class="head"><tr>
        <td><h2>{{ $tracking['type'] }} #{{ $tracking['number'] }}</h2></td>
        <td style="text-align:right">@if (! empty($tracking['date']))Émis le {{ $tracking['date']->format('d/m/Y') }}@endif</td>
    </tr></table>
    <table class="head" style="margin-top:1mm"><tr>
        <td style="width:50%"><strong>Client :</strong> {{ $tracking['client'] ?? '—' }}@if (! empty($tracking['project']))<br><strong>Projet :</strong> {{ $tracking['project'] }}@endif</td>
        <td>@if (! empty($tracking['title']))<strong>Description :</strong> {{ $tracking['title'] }}@endif</td>
    </tr></table>

    @if ($tSections)
    <table class="recap">
        <thead><tr>
            <th>Désignation</th>
            <th style="width:11%" class="center">Quantité</th>
            <th style="width:15%" class="num">Prix</th>
            <th style="width:16%" class="num">Total</th>
        </tr></thead>
        <tbody>
        @foreach ($tSections as $section)
            @if ($section['title'])<tr class="sec"><td colspan="4">{{ $section['title'] }}</td></tr>@endif
            @foreach ($section['lines'] as $line)
                <tr>
                    <td>{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/', ' ', (string) $line['designation']), 110) }}</td>
                    <td class="center">{{ $tQty($line['quantity']) }}@if ($line['unit']) {{ $line['unit'] }}@endif</td>
                    <td class="num">{{ $tMoney($line['unit_price']) }}</td>
                    <td class="num">{{ $tMoney($line['total']) }}</td>
                </tr>
            @endforeach
            @if ($section['subtotal'] !== null)<tr class="sub"><td colspan="3">Sous-total</td><td class="num">{{ $tMoney($section['subtotal']) }} {{ $tSymbol }}</td></tr>@endif
        @endforeach
        </tbody>
    </table>
    @endif

    <table class="sum">
        @foreach ($tracking['totals'] ?? [['label' => 'Total', 'value' => $tracking['total'], 'grand' => true]] as $t)
            <tr @class(['grand' => $t['grand'] ?? false])><td>{{ $t['label'] }}</td><td class="num">{{ $t['value'] < 0 ? '− ' : '' }}{{ $tMoney(abs($t['value'])) }} {{ $tSymbol }}</td></tr>
        @endforeach
    </table>

    <table class="todo">
        <thead><tr>
            <th>À faire</th>
            <th style="width:17%" class="num">Montant</th>
            <th style="width:24%">Déposé</th>
            <th style="width:24%">Payé</th>
        </tr></thead>
        <tbody>
        @foreach ($tracking['rows'] as $row)
            <tr>
                <td>{{ $row['label'] }}</td>
                <td class="num">{{ $row['amount'] !== null ? $tMoney($row['amount']) : '' }}</td>
                <td>{!! $tCheck($row['deposited_at'] !== null, $row['deposited_at']) !!}</td>
                <td>@if ($row['payable'] ?? true){!! $tCheck($row['paid'], $row['paid_at']) !!}@else — @endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div style="margin-top:3mm"><strong>Observations</strong></div>
    <table class="notes"><tr><td></td></tr><tr><td></td></tr><tr><td></td></tr></table>
</div>
@endif
