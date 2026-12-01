{{-- En-tête des fiches de l'ESP : logo, université, école, département, sous-titre. --}}
<table class="head"><tr>
    <td class="logo">@if ($schoolLogo)<img src="{{ $schoolLogo }}" alt="">@endif</td>
    <td>
        <div class="names">
            UNIVERSITÉ CHEIKH ANTA DIOP DAKAR<br>
            ÉCOLE SUPÉRIEURE POLYTECHNIQUE<br>
            DÉPARTEMENT {{ mb_strtoupper($dept) }}
        </div>
        <div class="stage">{{ $subtitle }}</div>
    </td>
</tr></table>
