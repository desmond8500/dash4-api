@php
    $theme = \App\Support\PdfTheme::for('synoptic');
    $perRow = $withEquipment ? 4 : 6;
    // Anonyme : ni projet, ni client, ni adresse (bâtiments déjà renommés par BuildingSynoptic::anonymize)
    $anonymous = $anonymous ?? false;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Synoptique{{ $anonymous ? '' : ' — '.$project->name }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    @page { margin: 28mm 12mm 20mm 12mm; }
    .page-break { page-break-before: always; }
    .title { margin-bottom: 3mm; }
    .title h1 { margin: 0; }
    .title .sub { font-size: 10px; color: #374151; }
    .facts { font-size: 9px; color: #4b5563; margin-top: 1mm; }
    .roof { width: 0; height: 0; margin: 2mm auto 0; border-left: 134mm solid transparent; border-right: 134mm solid transparent; border-bottom: 9mm solid {{ $theme['main'] }}; }
    .building { border: 1.6px solid {{ $theme['main'] }}; border-top: none; }
    .building > tbody > tr > td { border-top: 1px solid {{ $theme['border'] }}; vertical-align: top; }
    .lvl { width: 26mm; background: {{ $theme['light'] }}; padding: 2mm; border-right: 1.2px solid {{ $theme['main'] }}; }
    .lvl .name { font-size: 12px; font-weight: bold; color: {{ $theme['dark'] }}; }
    .lvl .info { font-size: 7.5px; color: #4b5563; margin-top: 1mm; }
    .area { padding: 1.5mm; }
    tr.level { page-break-inside: avoid; }
    .rooms { border-collapse: separate; border-spacing: 1.5mm; }
    .rooms td { vertical-align: top; }
    .room { border: 1px solid #9ca3af; border-radius: 2px; padding: 1.5mm; background: #fff; }
    .room .rname { font-weight: bold; font-size: 9px; margin-bottom: 0.8mm; }
    .room.common { border-style: dashed; background: #f9fafb; }
    .empty { color: #9ca3af; font-size: 8.5px; padding: 2mm; font-style: italic; }
    .eq { font-size: 7.5px; line-height: 1.35; }
    .eq.child { padding-left: 3mm; color: #374151; }
    .dot { display: inline-block; width: 2.2mm; height: 2.2mm; border-radius: 1px; margin-right: 0.8mm; }
    .status { font-size: 6.5px; }
    .model { color: #6b7280; }
    .ground td { padding: 0; height: 3mm; background: #a16207; border-top: 1.6px solid #713f12 !important; }
    .ground .label { color: #fff; font-size: 7px; text-align: center; letter-spacing: 1px; }
    .footing { height: 2mm; background: {{ $theme['main'] }}; }
    .legend { margin-top: 4mm; font-size: 8.5px; }
    .legend td { padding: 0.8mm 2mm 0.8mm 0; vertical-align: top; }
    .legend .head { font-weight: bold; color: {{ $theme['dark'] }}; padding-right: 3mm; white-space: nowrap; }
    .chip { display: inline-block; margin: 0 3mm 1mm 0; white-space: nowrap; }
    .section { margin-top: 4mm; page-break-inside: avoid; }
    .section h3 { font-size: 10.5px; margin: 0 0 1.5mm; }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null])

@php
    $equipmentList = function (array $items) {
        $out = '';
        foreach ($items as $g) {
            $out .= '<div class="eq'.($g['child'] ? ' child' : '').'">'
                .'<span class="dot" style="background:'.e($g['color']).'"></span>'
                .($g['child'] ? '↳ ' : '')
                .'<strong>'.$g['quantity'].' ×</strong> '.e($g['name'])
                .($g['model'] ? ' <span class="model">'.e($g['model']).'</span>' : '')
                .' <span class="status" style="color:'.e($g['status_color']).'">'.e($g['status']).'</span>'
                .'</div>';
        }

        return $out;
    };
@endphp

@forelse ($buildings as $bi => $b)
    @if ($bi > 0)<div class="page-break"></div>@endif
    <div class="title">
        <h1>Synoptique — {{ $b['name'] }}</h1>
        @unless ($anonymous)
            <div class="sub">{{ $project->name }}@if ($project->client) · {{ $project->client->name }}@endif @if ($project->address) · {{ $project->address }}@endif</div>
        @endunless
        <div class="facts">
            {{ count($b['levels']) }} niveau(x) · {{ $b['rooms_count'] }} pièce(s)
            @if ($withEquipment) · {{ $b['count'] }} équipement(s)@endif
            · édité le {{ now()->format('d/m/Y') }}
        </div>
        @if ($b['description'])<div class="md muted">@markdown($b['description'])</div>@endif
    </div>

    <div class="roof"></div>
    <table class="building">
        @forelse ($b['levels'] as $li => $l)
            @if ($b['ground'] === $li)
                <tr class="ground"><td colspan="2"><div class="label">NIVEAU DU SOL</div></td></tr>
            @endif
            <tr class="level">
                <td class="lvl">
                    <div class="name">{{ $l['name'] }}</div>
                    <div class="info">
                        {{ count($l['rooms']) }} pièce(s)
                        @if ($withEquipment && $l['count'])<br>{{ $l['count'] }} équipement(s)@endif
                    </div>
                </td>
                <td class="area">
                    @php
                        $cells = $l['rooms'];
                        if ($withEquipment && count($l['level_equipment'])) {
                            $cells[] = ['name' => 'Sur le niveau', 'equipment' => $l['level_equipment'], 'common' => true];
                        }
                    @endphp
                    @if (count($cells))
                        <table class="rooms">
                            @foreach (array_chunk($cells, $perRow) as $chunk)
                                <tr>
                                    @foreach ($chunk as $cell)
                                        <td style="width: {{ round(100 / $perRow, 2) }}%">
                                            <div class="room{{ ($cell['common'] ?? false) ? ' common' : '' }}">
                                                <div class="rname">{{ $cell['name'] }}</div>
                                                @if ($withEquipment)
                                                    @if (count($cell['equipment'])){!! $equipmentList($cell['equipment']) !!}@else<div class="eq muted">—</div>@endif
                                                @endif
                                            </div>
                                        </td>
                                    @endforeach
                                    @for ($i = count($chunk); $i < $perRow; $i++)<td style="width: {{ round(100 / $perRow, 2) }}%"></td>@endfor
                                </tr>
                            @endforeach
                        </table>
                    @else
                        <div class="empty">Aucune pièce renseignée.</div>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="2"><div class="empty">Aucun niveau renseigné : ajoutez-les (ou générez-les) dans l'onglet Chantier.</div></td></tr>
        @endforelse
        <tr><td colspan="2" class="footing"></td></tr>
    </table>

    @if ($withEquipment && count($b['unplaced']))
        <div class="section">
            <h3>Dans le bâtiment, sans niveau précisé</h3>
            <div class="room common">{!! $equipmentList($b['unplaced']) !!}</div>
        </div>
    @endif

    @if ($withEquipment)
        <table class="legend" style="width:auto">
            <tr>
                <td class="head">Systèmes</td>
                <td>
                    @forelse ($b['systems'] as $s)
                        <span class="chip"><span class="dot" style="background: {{ $s['color'] }}"></span>{{ $s['name'] }} ({{ $s['count'] }})</span>
                    @empty
                        <span class="muted">Aucun équipement dans ce bâtiment.</span>
                    @endforelse
                </td>
            </tr>
            <tr>
                <td class="head">États</td>
                <td>@foreach ($statuses as $st)<span class="chip" style="color: {{ $st['color'] }}">■ {{ $st['label'] }}</span>@endforeach</td>
            </tr>
        </table>
    @endif
@empty
    <h1>Synoptique{{ $anonymous ? '' : ' — '.$project->name }}</h1>
    <p class="muted">Aucun bâtiment renseigné : ajoutez-les dans l'onglet Chantier du projet.</p>
@endforelse

@if ($withEquipment && count($outside))
    <div class="section">
        <h3>Hors bâtiment</h3>
        <div class="room common">{!! $equipmentList($outside) !!}</div>
    </div>
@endif
</body>
</html>
