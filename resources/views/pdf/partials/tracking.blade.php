{{-- Page de suivi en noir et blanc, en fin de devis, d'acompte ou de facture : petit tableau à cocher
     « Déposé » / « Payé » (une case cochée et sa date quand l'information est connue, sinon à remplir à la main).
     $tracking = ['type' => 'Devis', 'number' => …, 'client' => …, 'project' => …, 'title' => …, 'total' => …,
                  'rows' => [['label' => …, 'amount' => …, 'deposited_at' => ?Carbon, 'paid_at' => ?Carbon, 'paid' => bool]]] --}}
@if (! empty($tracking))
@php
    $tMoney = fn ($v) => number_format((float) $v, 0, ',', ' ');
    $tSymbol = ['XOF' => 'F CFA', 'EUR' => '€', 'USD' => '$'][$currency] ?? $currency;
    $tCheck = fn ($done, $at) => $done
        ? '<span class="bw-box">&#x2612;</span> '.($at ? e($at->format('d/m/Y')) : '<span class="bw-blank">___ / ___ / ______</span>')
        : '<span class="bw-box">&#x2610;</span> <span class="bw-blank">___ / ___ / ______</span>';
@endphp
<style>
    .bw, .bw td, .bw th { color: #000 !important; background: #fff !important; }
    .bw h2 { font-size: 15px; margin: 0 0 1mm; color: #000; text-transform: uppercase; letter-spacing: .5px; }
    .bw .info td { padding: 0.8mm 0; font-size: 10.5px; }
    .bw .todo { margin-top: 5mm; border: 1.5px solid #000; }
    .bw .todo th { border: 1px solid #000; padding: 2mm; font-size: 10px; text-align: left; text-transform: uppercase; }
    .bw .todo td { border: 1px solid #000; padding: 3mm 2mm; font-size: 10.5px; vertical-align: middle; }
    .bw .bw-box { font-size: 14px; }
    .bw .bw-blank { color: #000; letter-spacing: .5px; }
    .bw .notes td { border-bottom: 1px solid #000; height: 8mm; }
</style>
<div class="bw" style="page-break-before: always">
    <h2>Suivi — {{ $tracking['type'] }} {{ $tracking['number'] }}</h2>
    <table class="info">
        <tr><td style="width:22%"><strong>Client</strong></td><td>{{ $tracking['client'] ?? '—' }}</td></tr>
        @if (! empty($tracking['project']))<tr><td><strong>Projet</strong></td><td>{{ $tracking['project'] }}</td></tr>@endif
        @if (! empty($tracking['title']))<tr><td><strong>Objet</strong></td><td>{{ $tracking['title'] }}</td></tr>@endif
        <tr><td><strong>Montant</strong></td><td>{{ $tMoney($tracking['total']) }} {{ $tSymbol }}</td></tr>
    </table>

    <table class="todo">
        <thead><tr>
            <th>Élément</th>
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

    <p style="margin-top:6mm"><strong>Observations</strong></p>
    <table class="notes"><tr><td></td></tr><tr><td></td></tr><tr><td></td></tr></table>
</div>
@endif
