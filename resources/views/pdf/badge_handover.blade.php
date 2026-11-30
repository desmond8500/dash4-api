@php $theme = \App\Support\PdfTheme::for('quote'); $date = fn ($d) => $d?->format('d/m/Y'); @endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Liste de remise des badges</title>
@include('pdf.partials.styles', ['theme' => $theme])
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null, 'neutral' => false])
<table class="doc-parties"><tr>
    <td style="width:58%">
        @php($templates = $badges->pluck('template.name')->filter()->unique())
        @if ($templates->isNotEmpty())<div><span class="label">Modèle :</span> {{ $templates->implode(', ') }}</div>@endif
        @php($projects = $badges->pluck('project.name')->filter()->unique())
        @if ($projects->isNotEmpty())<div><span class="label">Projet :</span> {{ $projects->implode(', ') }}</div>@endif
    </td>
    <td class="doc-title">
        <div class="type">Remise des badges</div>
        <div class="date">Le {{ now()->format('d/m/Y') }} — {{ $badges->count() }} badge(s)</div>
    </td>
</tr></table>

<table class="lines" style="margin-top:5mm">
    <thead><tr>
        <th class="center" style="width:6%">N°</th>
        <th>Nom</th>
        <th style="width:20%">Société</th>
        <th class="center" style="width:13%">Badge</th>
        <th class="center" style="width:12%">Validité</th>
        <th class="center" style="width:12%">Date</th>
        <th class="center" style="width:17%">Signature</th>
    </tr></thead>
    <tbody>
    @foreach ($badges as $b)
        <tr style="height:11mm">
            <td class="center">{{ $loop->iteration }}</td>
            <td><strong>{{ $b->holder?->fullName() }}</strong>@if ($b->holder?->job_title)<div class="ref">{{ $b->holder->job_title }}</div>@endif</td>
            <td>{{ $b->holder?->client?->name ?? $b->holder?->company_name }}</td>
            <td class="center">{{ $b->number ?? '—' }}</td>
            <td class="center">{{ $date($b->valid_until) ?? '—' }}</td>
            <td></td>
            <td></td>
        </tr>
    @endforeach
    </tbody>
</table>
</body>
</html>
