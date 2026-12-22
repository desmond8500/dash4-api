{{-- En-tête et pied de page des PDF (modèle des devis Dash3) : logo et nom à gauche, coordonnées à droite,
     filet bleu ; pied avec mentions légales (et banque si $bank).
     $neutral : document neutre, sans aucune information de l'entreprise.
     $branded : document d'un sous-projet au nom du client du projet parent ($company est alors ce client) :
     jamais les coordonnées bancaires de l'entreprise.
     Le numéro de page « Page 3 / 5 » est écrit par QuotePdf::paged() après le rendu. --}}
@php $bank = ($branded ?? false) ? null : ($bank ?? null); @endphp
@if (! ($neutral ?? false))
<header>
    <table><tr>
        <td style="width:60%">
            <table style="width:auto"><tr>
                @if ($logo && ($showLogo ?? true))<td><img class="logo" src="{{ $logo }}" alt=""></td>@endif
                <td class="brand">{{ $company->name }}</td>
            </tr></table>
        </td>
        <td class="company">
            @if ($company->legal_form){{ $company->legal_form }}<br>@endif
            @if ($company->address){{ $company->address }}@if ($company->city), {{ $company->city }}@endif<br>@endif
            @if ($company->phone){{ $company->phone }}@endif @if ($company->email) · {{ $company->email }}@endif
        </td>
    </tr></table>
</header>

<footer>
    <strong>{{ $company->name }}</strong>@if ($company->email) — {{ $company->email }}@endif<br>
    @if ($company->ninea)NINEA : {{ $company->ninea }}@endif
    @if ($company->rccm) — RC : {{ $company->rccm }}@endif
    @if ($company->share_capital) — Capital : {{ $company->share_capital }}@endif
    @if (isset($bank) && $bank) — {{ $bank->bank_name }} : {{ $bank->account_number }}@if ($bank->iban) · IBAN {{ $bank->iban }}@endif @if ($bank->bic) · BIC {{ $bank->bic }}@endif @endif
    @if ($company->legal_mentions)<br>{{ $company->legal_mentions }}@endif
</footer>
@endif
