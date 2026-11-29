{{-- Lignes d'un devis par section, avec sous-totaux. $q : le devis (sections visibles et lignes chargées). --}}
<table class="lines">
    <thead><tr>
        <th>Désignation</th>
        <th class="center" style="width:12%">Quantité</th>
        <th class="center" style="width:15%">Prix</th>
        <th class="center" style="width:16%">Total</th>
    </tr></thead>
    @foreach ($q->sections as $section)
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
