{{-- An egg size without words: every size in a row from smallest to biggest, this one coloured in,
     with one dot for the smallest, two for the next and so on. $position = 1, 2, 3…; $count = how many sizes. --}}
@php($width = $count * 46)
<svg class="egg-size" viewBox="0 0 {{ $width }} 74" style="width: {{ $width * 1.35 }}px" fill="none" aria-hidden="true">
    @for($n = 1; $n <= $count; $n++)
        @php($scale = $count > 1 ? 0.5 + 0.5 * ($n - 1) / ($count - 1) : 1)
        {{-- All eggs stand on the same line so their heights can be compared. --}}
        <g transform="translate({{ ($n - 0.5) * 46 }} 56) scale({{ round($scale, 3) }})">
            <path @class(['egg-size__egg', 'is-this' => $n === $position]) vector-effect="non-scaling-stroke" d="M0 -52C11 -52 20 -33 20 -20A20 20 0 0 1 -20 -20C-20 -33 -11 -52 0 -52Z"/>
        </g>
    @endfor
    @for($dot = 1; $dot <= $position; $dot++)
        <circle class="egg-size__dot" cx="{{ ($position - 0.5) * 46 + ($dot - ($position + 1) / 2) * 12 }}" cy="67" r="4.5"/>
    @endfor
</svg>
