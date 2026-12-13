@php
    $theme = \App\Support\PdfTheme::for('synoptic');
    $H = $rack->height_u;
    // Hauteur d'une unité : la baie tient sur la page (environ 200 mm), 6 mm au plus
    $u = min(6.0, round(198 / max($H, 1), 2));
    $both = count($faces) > 1;
    $faceNames = ['front' => 'Face avant', 'rear' => 'Face arrière'];
    $T = \App\Support\RackTypes::class;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>{{ $rack->name }} — {{ $project->name }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    .title h1 { margin: 0; }
    .title .sub { font-size: 10px; color: #374151; }
    .faces { width: 100%; }
    .faces > tbody > tr > td { vertical-align: top; padding: 0 3mm; }
    .face-name { text-align: center; font-weight: bold; color: {{ $theme['dark'] }}; margin-bottom: 1.5mm; font-size: 10px; }
    .rack { border-collapse: collapse; margin: 0 auto; }
    .rack td { padding: 0; }
    .num { width: 7mm; font-size: 6.5px; color: #6b7280; text-align: center; background: #111827; color: #d1d5db; border-bottom: 0.3px solid #374151; }
    .slot { width: {{ $both ? '62mm' : '96mm' }}; background: #f3f4f6; border-bottom: 0.3px dashed #d1d5db; }
    .item { border: 0.8px solid #111827; text-align: center; vertical-align: middle; font-size: 7.5px; line-height: 1.15; overflow: hidden; }
    .item .t { font-size: 6px; opacity: 0.85; }
    .frame-top, .frame-bottom { height: 3mm; background: #111827; }
    .feet td { height: 2mm; }
    .list { margin-top: 6mm; }
    .list th { background: {{ $theme['main'] }}; color: #fff; font-size: 8.5px; padding: 1.5mm; text-align: left; }
    .list td { font-size: 8.5px; padding: 1.2mm 1.5mm; border-bottom: 0.5px solid {{ $theme['border'] }}; vertical-align: top; }
    .sw { display: inline-block; width: 2.6mm; height: 2.6mm; border-radius: 1px; margin-right: 1mm; }
    .stats { font-size: 9px; color: #4b5563; margin-top: 1mm; }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null])

<div class="title">
    <h1>{{ \Illuminate\Support\Str::startsWith(mb_strtolower($rack->name), ['baie', 'rack', 'armoire', 'coffret']) ? $rack->name : 'Baie '.$rack->name }}</h1>
    <div class="sub">{{ $project->name }}@if ($project->client) · {{ $project->client->name }}@endif @if ($place) · {{ $place }}@endif</div>
    @php
        $usedFront = $faces['front']->sum('height_u');
    @endphp
    <div class="stats">
        {{ $H }} U
        @if ($rack->depth_mm) · profondeur {{ $rack->depth_mm }} mm @endif
        · face avant : {{ $usedFront }} U occupé(s), {{ $H - $usedFront }} libre(s)
        @if ($both) · face arrière : {{ $faces['rear']->sum('height_u') }} U occupé(s)@endif
        · édité le {{ now()->format('d/m/Y') }}
    </div>
    @if ($rack->description)<div class="md muted">@markdown($rack->description)</div>@endif
</div>

<table class="faces" style="margin-top: 4mm">
    <tr>
        @foreach ($faces as $face => $items)
            <td>
                @if ($both)<div class="face-name">{{ $faceNames[$face] }}</div>@endif
                @php
                    $byTop = $items->keyBy(fn ($i) => $i->topU());
                    $covered = [];
                    foreach ($items as $i) { for ($k = $i->position_u; $k <= $i->topU(); $k++) { $covered[$k] = true; } }
                @endphp
                <table class="rack">
                    <tr><td colspan="3" class="frame-top"></td></tr>
                    @for ($n = $H; $n >= 1; $n--)
                        <tr style="height: {{ $u }}mm">
                            <td class="num" style="height: {{ $u }}mm">{{ $n }}</td>
                            @if (isset($byTop[$n]))
                                @php
                                    $i = $byTop[$n];
                                    $bg = $i->color ?: $T::color($i->type);
                                    $fg = $T::textOn($bg);
                                    $name = $i->label ?: $T::label($i->type);
                                @endphp
                                <td class="item" rowspan="{{ $i->height_u }}" style="background: {{ $bg }}; color: {{ $fg }}; height: {{ round($u * $i->height_u, 2) }}mm">
                                    <strong>{{ $name }}</strong>
                                    @if ($i->label && $i->height_u * $u >= 7)<div class="t">{{ $T::label($i->type) }} · {{ $i->height_u }} U</div>@elseif ($i->height_u * $u >= 7)<div class="t">{{ $i->height_u }} U</div>@endif
                                </td>
                            @elseif (! isset($covered[$n]))
                                <td class="slot"></td>
                            @endif
                            <td class="num">{{ $n }}</td>
                        </tr>
                    @endfor
                    <tr><td colspan="3" class="frame-bottom"></td></tr>
                </table>
            </td>
        @endforeach
    </tr>
</table>

<table class="list">
    <thead><tr><th style="width:16mm">U</th><th style="width:20mm">Face</th><th>Élément</th><th>Type</th><th>Équipement du chantier</th><th>Notes</th></tr></thead>
    <tbody>
        @forelse ($rack->items->sortByDesc(fn ($i) => $i->topU()) as $i)
            <tr>
                <td>{{ $i->height_u > 1 ? 'U'.$i->position_u.'–'.$i->topU() : 'U'.$i->position_u }}</td>
                <td>{{ $faceNames[$i->face] ?? $i->face }}</td>
                <td><span class="sw" style="background: {{ $i->color ?: $T::color($i->type) }}"></span>{{ $i->label ?: $T::label($i->type) }}</td>
                <td>{{ $T::label($i->type) }} · {{ $i->height_u }} U</td>
                <td>@if ($i->equipment){{ $i->equipment->name }}@if ($i->equipment->model) ({{ $i->equipment->model }})@endif @if ($i->equipment->installedSystem)<span class="muted"> · {{ $i->equipment->installedSystem->name }}</span>@endif @else <span class="muted">—</span>@endif</td>
                <td>{{ $i->notes }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">Baie vide.</td></tr>
        @endforelse
    </tbody>
</table>
</body>
</html>
