<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Badges — planches A4</title>
<style>
    @page { margin: 0; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; font-family: DejaVu Sans, sans-serif; }
    .page { position: relative; width: 210mm; height: 296mm; overflow: hidden; }
    .break { page-break-after: always; }
    .card { position: absolute; overflow: hidden; background: #fff; }
    .cut { position: absolute; border-color: #9ca3af; border-style: dashed; border-width: 0; }
    .side { position: absolute; left: 0; right: 0; bottom: 4mm; text-align: center; font-size: 7pt; color: #6b7280; }
</style>
</head>
<body>
{{-- Planches : 10 cartes en paysage, 9 en portrait ; traits de coupe ; versos en miroir sur la planche suivante --}}
@foreach ($pages as $p)
    <div class="page @if (! $loop->last) break @endif">
        @foreach ($p['slots'] as $s)
            @php($face = $p['side'] === 'front' ? $s['card']['front'] : ($s['card']['back'] ?? []))
            @php($bg = $p['side'] === 'front' ? $s['card']['front_bg'] : $s['card']['back_bg'])
            <div class="card" style="left: {{ $p['x0'] + $s['col'] * $p['w'] }}mm; top: {{ $p['y0'] + $s['row'] * $p['h'] }}mm; width: {{ $p['w'] }}mm; height: {{ $p['h'] }}mm;">
                @include('pdf.partials.badge_face', ['elements' => $face, 'w' => $p['w'], 'h' => $p['h'], 'bg' => $bg])
            </div>
        @endforeach
        @for ($r = 0; $r <= $p['rows']; $r++)
            <div class="cut" style="left: 0; width: 210mm; top: {{ $p['y0'] + $r * $p['h'] }}mm; border-top-width: 0.15mm;"></div>
        @endfor
        @for ($c = 0; $c <= $p['cols']; $c++)
            <div class="cut" style="top: 0; height: 296mm; left: {{ $p['x0'] + $c * $p['w'] }}mm; border-left-width: 0.15mm;"></div>
        @endfor
        <div class="side">{{ $p['side'] === 'front' ? 'Rectos' : 'Versos — imprimer au dos de la planche précédente (retournement bord long)' }}</div>
    </div>
@endforeach
</body>
</html>
