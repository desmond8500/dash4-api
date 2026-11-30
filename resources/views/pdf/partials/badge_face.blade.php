{{--
    Une face de badge : $elements (éléments résolus : value, src), $w et $h en mm, $bg (fond, data URI ou null).
    Chaque élément est placé en absolu, en mm, dans l'ordre (le dernier par-dessus). Mêmes règles que l'aperçu du web.
--}}
@if ($bg)<img src="{{ $bg }}" alt="" style="position:absolute; left:0; top:0; width:{{ $w }}mm; height:{{ $h }}mm;">@endif
@foreach ($elements as $e)
    @php
        $box = "position:absolute; left:{$e['x']}mm; top:{$e['y']}mm; width:{$e['w']}mm; height:{$e['h']}mm; overflow:hidden;";
        $radius = isset($e['radius']) ? "border-radius:{$e['radius']}mm;" : '';
        $border = isset($e['border_color']) ? "border:0.25mm solid {$e['border_color']};" : '';
        $fill = isset($e['background']) ? "background-color:{$e['background']};" : '';
        $size = (float) ($e['font_size'] ?? 7);
        $font = 'font-size:'.$size.'pt; line-height:1.15;'
            .(! empty($e['bold']) ? ' font-weight:bold;' : '')
            .(! empty($e['italic']) ? ' font-style:italic;' : '')
            .(! empty($e['uppercase']) ? ' text-transform:uppercase;' : '')
            .' color:'.($e['color'] ?? '#111827').';'
            .' text-align:'.($e['align'] ?? 'left').';';
    @endphp
    @switch($e['type'])
        @case('shape')
            <div style="{{ $box }} {{ $fill }} {{ $border }} {{ $radius }}"></div>
            @break
        @case('photo')
            <div style="{{ $box }} {{ $border }} {{ $radius }} background-color:#f3f4f6;">
                @if ($e['src'])<img src="{{ $e['src'] }}" alt="" style="width:{{ $e['w'] }}mm; height:{{ $e['h'] }}mm;">@endif
            </div>
            @break
        @case('logo')
            @if ($e['src'])<div style="{{ $box }} {{ $fill }} {{ $radius }}"><img src="{{ $e['src'] }}" alt="" style="max-width:{{ $e['w'] }}mm; max-height:{{ $e['h'] }}mm;"></div>@endif
            @break
        @default
            @if ($e['value'] !== '')
                <div style="{{ $box }} {{ $fill }} {{ $border }} {{ $radius }} {{ $font }}">
                    @if ($e['type'] === 'field' && ! empty($e['label']))<div style="font-size:{{ round($size * 0.72, 1) }}pt; font-weight:normal; text-transform:uppercase; opacity:0.75;">{{ $e['label'] }}</div>@endif
                    {!! nl2br(e($e['value'])) !!}
                </div>
            @endif
    @endswitch
@endforeach
