{{-- Signature et cachet de l'entreprise côte à côte, toujours sur la même ligne (deux cellules d'un tableau). --}}
@if ($signature || $stamp)
<table class="signs"><tr>
    @if ($signature)<td><img src="{{ $signature }}" alt=""></td>@endif
    @if ($stamp)<td><img src="{{ $stamp }}" alt=""></td>@endif
</tr></table>
@endif
