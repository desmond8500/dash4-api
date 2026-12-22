@php
    $theme = \App\Support\PdfTheme::for('quote_quantities');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');
    $project = $quantity->project;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Quantitatif — {{ $quantity->name }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    h2 { font-size: 13px; color: {{ $theme['main'] }}; margin: 6mm 0 1mm; border-bottom: 2px solid {{ $theme['main'] }}; padding-bottom: 1mm; }
    h3 { font-size: 11px; margin: 5mm 0 1mm; color: {{ $theme['dark'] }}; }
    .level { page-break-inside: auto; }
    tr.total td { font-weight: bold; background: #f3f4f6; }
    .note { font-size: 8px; color: #6b7280; }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null])

<h1>Quantitatif — {{ $quantity->name }}</h1>
<div class="muted">
    Quantitatif de chantier · {{ now()->format('d/m/Y') }}
    @if ($mode === 'merged') · fusionné @elseif ($mode === 'levels') · détaillé par niveau @else · fusionné et détaillé par niveau @endif
    · sans prix
</div>
@if ($project)<div style="margin-top:3mm"><strong>Projet :</strong> {{ $project->name }}</div>@endif
@if ($project?->client)<div><strong>Client :</strong> {{ $project->client->name }}</div>@endif
@if ($quantity->building)<div><strong>Bâtiment :</strong> {{ $quantity->building->name }}</div>@endif
@if ($quantity->installedSystem)<div><strong>Système :</strong> {{ $quantity->installedSystem->name }}</div>@endif
@if ($quantity->description)<div class="md muted" style="margin-top:2mm">@markdown($quantity->description)</div>@endif

@if ($quantity->rows->isEmpty())
    <p class="muted" style="margin-top:6mm">Ce quantitatif est vide.</p>
@endif

@if ($merged && count($merged))
    <h2>Quantitatif fusionné</h2>
    <div class="note">Une ligne par article, quantités de tous les emplacements additionnées ({{ $places }} emplacement(s)).</div>
    <table class="lines">
        <thead><tr>
            <th style="width:6%">#</th>
            <th>Désignation</th>
            <th style="width:28%">Référence</th>
            <th class="center" style="width:15%">Quantité</th>
        </tr></thead>
        <tbody>
        @foreach ($merged as $i => $row)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td class="pre">{{ $row['designation'] }}</td>
                <td class="ref pre">{{ $row['reference'] }}</td>
                <td class="center">{{ $qty($row['quantity']) }}@if ($row['unit']) {{ $row['unit'] }}@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif

@if ($levels && count($levels))
    @if ($merged && count($merged))<div style="page-break-before: always"></div>@endif
    <h2>Détail par niveau</h2>
    @foreach ($levels as $section)
        <div class="level">
            <h3>{{ $section['title'] }}</h3>
            <table class="lines">
                <thead><tr>
                    <th style="width:22%">Pièce</th>
                    <th>Désignation</th>
                    <th style="width:22%">Référence</th>
                    <th class="center" style="width:13%">Quantité</th>
                </tr></thead>
                <tbody>
                @foreach ($section['rows'] as $row)
                    <tr>
                        <td>{{ $row['place'] }}</td>
                        <td class="pre">{{ $row['designation'] }}@if ($row['description'])<br><span class="note">{{ $row['description'] }}</span>@endif</td>
                        <td class="ref pre">{{ $row['reference'] }}</td>
                        <td class="center">{{ $qty($row['quantity']) }}@if ($row['unit']) {{ $row['unit'] }}@endif</td>
                    </tr>
                @endforeach
                @if (count($section['rows']) > 1)
                    @foreach ($section['totals'] as $t)
                        <tr class="total">
                            <td>Total du niveau</td>
                            <td class="pre">{{ $t['designation'] }}</td>
                            <td class="ref pre">{{ $t['reference'] }}</td>
                            <td class="center">{{ $qty($t['quantity']) }}@if ($t['unit']) {{ $t['unit'] }}@endif</td>
                        </tr>
                    @endforeach
                @endif
                </tbody>
            </table>
        </div>
    @endforeach
@endif
</body>
</html>
