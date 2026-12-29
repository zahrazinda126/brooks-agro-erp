{{-- Daily counts as an area line. $days: [label, count] rows; $label: what is counted. --}}
@php
    $chartId = 'chart-'.Str::slug($label);
    $max = max(1, $days->max('count'));
    $points = $days->values()->map(fn ($day, $i) => [round(34 + $i * (556 / max(1, $days->count() - 1)), 1), round(160 - $day['count'] / $max * 140, 1)]);
    $line = $points->map(fn ($p) => $p[0].','.$p[1])->join(' ');
@endphp
<svg class="sys-chart" viewBox="0 0 600 190" role="img" aria-label="{{ $label }}: {{ $days->map(fn ($d) => $d['label'].' '.$d['count'])->join(', ') }}">
    <defs><linearGradient id="{{ $chartId }}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="var(--fh-primary)" stop-opacity=".28"/><stop offset="1" stop-color="var(--fh-primary)" stop-opacity=".02"/></linearGradient></defs>
    @foreach (array_unique([0, (int) ceil($max / 2), $max]) as $tick)
        @php $y = 160 - $tick / $max * 140; @endphp
        <line x1="34" x2="590" y1="{{ $y }}" y2="{{ $y }}" class="sys-chart__grid"/>
        <text x="26" y="{{ $y + 4 }}" text-anchor="end">{{ $tick }}</text>
    @endforeach
    <polygon points="34,160 {{ $line }} 590,160" fill="url(#{{ $chartId }})"/>
    <polyline points="{{ $line }}" class="sys-chart__line"/>
    @foreach ($days as $i => $day)
        <circle cx="{{ $points[$i][0] }}" cy="{{ $points[$i][1] }}" r="3.5"><title>{{ $day['label'] }}: {{ $day['count'] }}</title></circle>
        @if ($i % 3 === 1)<text x="{{ $points[$i][0] }}" y="182" text-anchor="{{ $loop->last ? 'end' : 'middle' }}">{{ $day['label'] }}</text>@endif
    @endforeach
</svg>
