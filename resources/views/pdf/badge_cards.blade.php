<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Badges</title>
<style>
    @page { margin: 0; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; font-family: DejaVu Sans, sans-serif; }
    /* Un rien moins haut que la page : une carte pile à la hauteur de la page en ferait déborder une vide */
    .card { position: relative; overflow: hidden; width: {{ $w }}mm; height: {{ $h - 0.3 }}mm; background: #fff; }
    .break { page-break-after: always; }
</style>
</head>
<body>
{{-- Une carte par page (imprimante à cartes) : le recto, puis le verso du même badge --}}
@foreach ($cards as $c)
    <div class="card @if (! $loop->last || $c['back'] !== null) break @endif">
        @include('pdf.partials.badge_face', ['elements' => $c['front'], 'w' => $c['w'], 'h' => $c['h'], 'bg' => $c['front_bg']])
    </div>
    @if ($c['back'] !== null)
        <div class="card @if (! $loop->last) break @endif">
            @include('pdf.partials.badge_face', ['elements' => $c['back'], 'w' => $c['w'], 'h' => $c['h'], 'bg' => $c['back_bg']])
        </div>
    @endif
@endforeach
</body>
</html>
