@php $theme = \App\Support\PdfTheme::for('internship'); $date = fn ($d) => $d?->format('d/m/Y'); @endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Rapport de stage — {{ $intern->fullName() }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    .section { margin-top: 6mm; }
    .section h3 { margin: 0 0 2mm; font-size: 11pt; border-bottom: 2px solid {{ $theme['main'] }}; color: {{ $theme['main'] }}; padding-bottom: 1mm; }
    .card { border: 1px solid {{ $theme['border'] }}; background: {{ $theme['pale'] }}; padding: 3mm 4mm; }
    .card td { padding: 0.8mm 3mm 0.8mm 0; vertical-align: top; }
    .card .label { color: #4b5563; width: 32mm; }
    .when { white-space: nowrap; width: 20mm; color: #374151; }
    .tag { font-size: 7.5pt; color: #4b5563; }
    .empty { color: #6b7280; font-style: italic; }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null])

<h1>Rapport de stage</h1>
<table class="card"><tr><td>
    <table>
        <tr><td class="label">Stagiaire</td><td><strong>{{ $intern->firstname }} {{ mb_strtoupper($intern->lastname) }}</strong></td></tr>
        <tr><td class="label">Année</td><td>{{ $intern->year }}</td></tr>
        <tr><td class="label">Période</td><td>du {{ $date($intern->start_date) }} au {{ $date($intern->end_date) }}</td></tr>
        <tr><td class="label">Durée</td><td>{{ $intern->duration() }}</td></tr>
        <tr><td class="label">Entreprise</td><td>{{ $company->name }}</td></tr>
    </table>
</td></tr></table>

@if ($intern->notes)
<div class="section">
    <h3>Présentation</h3>
    <div class="md">@markdown($intern->notes)</div>
</div>
@endif

<div class="section">
    <h3>Projets</h3>
    @forelse ($activities['projects'] as $p)
        <div>• {{ $p->name }}</div>
    @empty
        <div class="empty">Aucun projet relevé sur la période.</div>
    @endforelse
</div>

<div class="section">
    <h3>Activités</h3>
    @if ($activities['manual']->isEmpty())
        <div class="empty">Aucune activité notée.</div>
    @else
        <table class="lines">
            <thead><tr><th style="width:20mm">Date</th><th>Activité</th><th style="width:40mm">Projet</th></tr></thead>
            <tbody>
            @foreach ($activities['manual'] as $a)
                <tr class="avoid-break">
                    <td class="when">{{ $date($a->date) }}</td>
                    <td><strong>{{ $a->title }}</strong>@if ($a->description)<div class="md">@markdown($a->description)</div>@endif</td>
                    <td>{{ $a->project?->name }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>

@if ($activities['journals']->isNotEmpty())
<div class="section">
    <h3>Interventions</h3>
    <table class="lines">
        <thead><tr><th style="width:20mm">Date</th><th>Rapport d'intervention</th><th style="width:40mm">Projet</th></tr></thead>
        <tbody>
        @foreach ($activities['journals'] as $j)
            <tr class="avoid-break">
                <td class="when">{{ $date($j->date) }}</td>
                <td>{{ $j->title }} <span class="tag">— {{ $j->type->label() }}</span></td>
                <td>{{ $j->project?->name }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif

@if ($activities['tasks']->isNotEmpty())
<div class="section">
    <h3>Tâches</h3>
    <table class="lines">
        <thead><tr><th style="width:20mm">Date</th><th>Tâche</th><th style="width:22mm">État</th><th style="width:40mm">Projet</th></tr></thead>
        <tbody>
        @foreach ($activities['tasks'] as $t)
            <tr class="avoid-break">
                <td class="when">{{ $date($t->starts_at ?? $t->due_date ?? $t->completed_at) }}</td>
                <td>{{ $t->title }}</td>
                <td>{{ $t->status->label() }}</td>
                <td>{{ $t->project?->name }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif

<div class="section avoid-break" style="text-align:right">
    <div>Fait le {{ now()->format('d/m/Y') }}</div>
    <div class="muted">Pour {{ $company->name }}</div>
    @include('pdf.partials.signature')
</div>
</body>
</html>
