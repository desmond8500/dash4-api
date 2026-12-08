{{-- Bas d'un devis, sans cadre : signature et cachet à gauche, totaux à droite. $q : le devis.
     $withoutTotal (option « sans total général ») : signature seule. --}}
<table class="bottom avoid-break"><tr>
    <td class="sign-cell" style="width:56%">@include('pdf.partials.signature')</td>
    <td>
        @if (empty($withoutTotal))
        <table class="totals">
            <tr><td>TOTAL HT</td><td class="num">{{ $money($q->subtotal) }} {{ $symbol }}</td></tr>
            @if ($q->discount_amount > 0)
                <tr class="light"><td>Remise ({{ rtrim(rtrim(number_format($q->discount_rate, 2, ',', ''), '0'), ',') }} %)</td><td class="num">− {{ $money($q->discount_amount) }} {{ $symbol }}</td></tr>
                <tr class="light"><td>Net HT</td><td class="num">{{ $money($q->subtotal - $q->discount_amount) }} {{ $symbol }}</td></tr>
            @endif
            @if ($q->tax_mode->value === 'vat')
                <tr><td>TVA ({{ rtrim(rtrim(number_format($q->vat_rate, 2, ',', ''), '0'), ',') }} %)</td><td class="num">{{ $money($q->tax_amount) }} {{ $symbol }}</td></tr>
                <tr class="grand"><td>TOTAL TTC</td><td class="num">{{ $money($q->total) }} {{ $symbol }}</td></tr>
            @elseif ($q->tax_mode->value === 'brs')
                <tr><td>Retenue BRS ({{ rtrim(rtrim(number_format($q->brs_rate, 2, ',', ''), '0'), ',') }} %)</td><td class="num">− {{ $money($q->tax_amount) }} {{ $symbol }}</td></tr>
                <tr class="grand"><td>NET À PAYER</td><td class="num">{{ $money($q->total) }} {{ $symbol }}</td></tr>
            @else
                <tr class="grand"><td>TOTAL</td><td class="num">{{ $money($q->total) }} {{ $symbol }}</td></tr>
            @endif
        </table>
        @endif
    </td>
</tr></table>
