{{-- En-tête d'un devis : client, projet, titre DEVIS / numéro / dates, description, introduction. $q : le devis. --}}
<table class="doc-parties"><tr>
    <td style="width:58%">
        <div><span class="label">Client :</span> {{ $q->clientDisplayName() }}</div>
        @if ($q->client?->address)<div class="muted pre" style="font-size:9.5px">{{ $q->client->address }}</div>@endif
        @if ($q->client?->phones->first() || $q->client?->emails->first())
            <div class="muted" style="font-size:9.5px">{{ $q->client?->phones->first()?->number }}@if ($q->client?->phones->first() && $q->client?->emails->first()) · @endif{{ $q->client?->emails->first()?->address }}</div>
        @endif
        @if ($q->project)<div style="margin-top:1mm"><span class="label">Projet :</span> {{ $q->project->name }}</div>@endif
    </td>
    <td class="doc-title">
        <div class="type">{{ $typeLabel ?? 'Devis' }}</div>
        <div class="number">#{{ $q->number }}</div>
        <div class="date">Émis le : {{ $date($q->issued_at) }}</div>
        @if ($q->valid_until)<div class="date">Valable jusqu'au : {{ $date($q->valid_until) }}</div>@endif
    </td>
</tr></table>

@if ($q->title)
<div style="margin-top:4mm"><div class="label">Description</div><div style="font-size:11px">{{ $q->title }}</div></div>
@endif

@if ($q->introduction)<div class="md" style="margin-top:5mm">@markdown($q->introduction)</div>@endif
