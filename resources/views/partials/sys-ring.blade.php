{{-- Ring with a legend. $parts: name => count, largest first; $centre: word in the middle; $rest: name for the smallest ones. --}}
@php
    $colours = ['#9b292d', '#d99a3d', '#3f6f8f', '#5c7d4a', '#7a5a86', '#c4705a', '#64748b'];
    // The smallest ones share the last slice, so the ring stays readable.
    $slices = $parts->count() > 7 ? $parts->take(6)->put($rest, $parts->slice(6)->sum()) : $parts;
    $total = max(1, $slices->sum());
    $offset = 0;
@endphp
<div class="sys-roles">
    <svg viewBox="0 0 120 120" aria-hidden="true">
        @foreach ($slices->values() as $i => $count)
            @php $part = $count / $total * 100; @endphp
            <circle cx="60" cy="60" r="46" pathLength="100" stroke="{{ $colours[$i % 7] }}" stroke-dasharray="{{ round(max(.5, $part - ($slices->count() > 1 ? .8 : 0)), 2) }} 100" stroke-dashoffset="{{ round(-$offset, 2) }}"/>
            @php $offset += $part; @endphp
        @endforeach
        <text x="60" y="56">{{ $centre }}</text><text x="60" y="74" class="sys-roles__total">{{ $slices->sum() }}</text>
    </svg>
    <ul>
        @foreach ($slices as $role => $count)
            <li><i style="background:{{ $colours[$loop->index % 7] }}"></i><span>{{ $role }}</span><b>{{ $count }}</b><small>{{ round($count / $total * 100) }}%</small></li>
        @endforeach
    </ul>
</div>
