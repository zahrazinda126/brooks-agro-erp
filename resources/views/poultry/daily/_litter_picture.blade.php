{{-- Litter without words: dark litter leaving the house, or clean light litter going in. $work = removed | laid --}}
<svg viewBox="0 0 150 80" fill="none" stroke="#4a2c1a" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    <ellipse cx="75" cy="73" rx="70" ry="4" fill="#ead9c4" stroke="none"/>
    <path d="M10 34v38h48V34" fill="#f4e3cd"/><path d="M4 36 34 12l30 24Z" fill="#9b292d"/>
    <path d="M12 72v-8q22-7 44 0v8Z" fill="{{ $work === 'laid' ? '#f0cf7a' : '#c9b8a4' }}"/>
    @if($work === 'laid')
        <path d="M104 40c-5 11-6 22-4 30 1 2 3 3 5 3h28c3 0 5-1 5-3 2-8 1-19-4-30Z" fill="#f7e6b5"/><path d="M104 40c3-6 8-8 15-8s12 2 15 8c-8 4-22 4-30 0Z" fill="#f0cf7a"/>
        <path d="m112 37 5-3m4 3 6-2" stroke="#c98a12"/><path d="M98 52H72m9-9-9 9 9 9" stroke="#2f7d4f" stroke-width="6"/>
    @else
        <path d="M96 73c4-19 12-30 23-30s19 11 24 30Z" fill="#5b3a22"/><path d="m108 62 6-3m4 9 7-2m-8-13 6 2m6 10 6-3" stroke="#a87c50"/>
        <path d="M66 52h26m-9-9 9 9-9 9" stroke="#9b292d" stroke-width="6"/>
    @endif
</svg>
