@php
    $theme = \App\Support\PdfTheme::for('synoptic');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Systèmes — {{ $project->name }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    h2 { font-size: 13px; color: {{ $theme['main'] }}; margin: 6mm 0 1mm; border-bottom: 2px solid {{ $theme['main'] }}; padding-bottom: 1mm; }
    h3 { font-size: 11px; margin: 5mm 0 1mm; color: {{ $theme['dark'] }}; }
    tr.total td { font-weight: bold; background: #f3f4f6; }
    .note { font-size: 8px; color: #6b7280; }
    .child { padding-left: 3mm; }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null])

<h1>{{ count($systems) === 1 ? 'Système — '.$systems[0]['name'] : 'Systèmes du chantier' }}</h1>
<div class="muted">
    {{ now()->format('d/m/Y') }}
    @if ($mode === 'merged') · fusionné @elseif ($mode === 'levels') · détaillé par niveau @else · fusionné et détaillé par niveau @endif
    · sans les équipements retirés · sans prix
</div>
<div style="margin-top:3mm"><strong>Projet :</strong> {{ $project->name }}</div>
@if ($project->client)<div><strong>Client :</strong> {{ $project->client->name }}</div>@endif
@if ($project->address)<div><strong>Adresse :</strong> {{ $project->address }}</div>@endif
@if (count($systems) > 1)
    <div><strong>Systèmes :</strong> @foreach ($systems as $i => $s){{ $i ? ' · ' : '' }}{{ $s['name'] }} ({{ $s['count'] }})@endforeach</div>
@endif

@if (collect($systems)->sum('count') === 0)
    <p class="muted" style="margin-top:6mm">Aucun équipement.</p>
@endif

@if ($merged && count($merged))
    <h2>Systèmes — fusionné</h2>
    <div class="note">Par système, une ligne par article (ou par équipement et modèle), quantités de tous les emplacements additionnées.</div>
    @foreach ($merged as $group)
        <h3>{{ $group['system'] }}</h3>
        <table class="lines">
            <thead><tr>
                <th style="width:6%">#</th>
                <th>Équipement</th>
                <th style="width:30%">Référence / modèle</th>
                <th class="center" style="width:13%">Quantité</th>
            </tr></thead>
            <tbody>
            @foreach ($group['rows'] as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td class="pre">{{ $row['designation'] }}</td>
                    <td class="ref pre">{{ $row['reference'] }}</td>
                    <td class="center">{{ $row['quantity'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endforeach
@endif

@if ($levels && count($levels))
    @if ($merged && count($merged))<div style="page-break-before: always"></div>@endif
    <h2>Détail par niveau</h2>
    @foreach ($levels as $section)
        <h3>{{ $section['title'] }}</h3>
        <table class="lines">
            <thead><tr>
                <th style="width:16%">Pièce</th>
                <th style="width:16%">Système</th>
                <th>Équipement</th>
                <th style="width:18%">Référence / modèle</th>
                <th class="center" style="width:7%">Qté</th>
                <th style="width:13%">État</th>
            </tr></thead>
            <tbody>
            @foreach ($section['rows'] as $row)
                <tr>
                    <td>{{ $row['place'] }}</td>
                    <td>{{ $row['system'] }}</td>
                    <td class="pre @if ($row['child']) child @endif">@if ($row['child'])↳ @endif{{ $row['designation'] }}@if ($row['serial'])<br><span class="note">N° {{ $row['serial'] }}</span>@endif</td>
                    <td class="ref pre">{{ $row['reference'] }}</td>
                    <td class="center">{{ $row['quantity'] }}</td>
                    <td>{{ $row['status'] }}</td>
                </tr>
            @endforeach
            @if (count($section['rows']) > 1)
                @foreach ($section['totals'] as $t)
                    <tr class="total">
                        <td>Total du niveau</td>
                        <td>{{ $t['system'] }}</td>
                        <td class="pre">{{ $t['designation'] }}</td>
                        <td class="ref pre">{{ $t['reference'] }}</td>
                        <td class="center">{{ $t['quantity'] }}</td>
                        <td></td>
                    </tr>
                @endforeach
            @endif
            </tbody>
        </table>
    @endforeach
@endif
</body>
</html>
