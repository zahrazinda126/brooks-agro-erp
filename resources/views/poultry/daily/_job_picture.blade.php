{{-- One set of coloured drawings for the attendant's jobs, all in the same style, for workers who may not read. $job = eggs | deaths | feed | water | sick | litter | problem --}}
<svg class="att-card__picture" viewBox="0 0 96 72" fill="none" stroke="#5a3420" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
@switch($job)
@case('eggs')
    <ellipse cx="48" cy="64" rx="40" ry="5" fill="#ead9c4" stroke="none"/>
    <ellipse cx="48" cy="24" rx="12" ry="15" fill="#f0c9a0"/>
    <ellipse cx="28" cy="32" rx="12" ry="15" fill="#fbead6"/>
    <ellipse cx="68" cy="32" rx="12" ry="15" fill="#fbead6"/>
    <path d="M8 40h80l-7 21a4 4 0 0 1-4 3H19a4 4 0 0 1-4-3Z" fill="#d9a55f"/>
    <path d="M12 49c8 5 16 5 24 0s16-5 24 0 16 5 24 0M18 57c7 4 13 4 20 0s13-4 20 0 13 4 20 0" stroke="#9a6228"/>
@break
@case('deaths')
    <ellipse cx="50" cy="65" rx="42" ry="4" fill="#ead9c4" stroke="none"/>
    <path d="M50 38 46 16m0 0-7-5m7 5V7m0 9 7-5M65 38l5-21m0 0-6-6m6 6 1-9m-1 9 8-4" stroke="#d9962b" stroke-width="3"/>
    <path d="M80 46c7-5 11-5 13-3-1 7-5 14-13 16Z" fill="#7a3417"/>
    <path d="M27 52c4-12 17-18 31-17 16 1 27 9 26 17-1 9-13 13-28 13-16 0-32-3-29-13Z" fill="#b9552b"/>
    <path d="M46 47c7-5 18-5 25 1-5 8-18 10-25-1Z" fill="#8d3d1c"/>
    <path d="M32 46c-5 0-8 2-10 4" stroke="#b9552b" stroke-width="9"/>
    <circle cx="17" cy="54" r="9" fill="#b9552b"/>
    <path d="M12 62c-2 4 1 6 3 4 1 3 5 2 5-1 3 1 4-2 2-4Z" fill="#d5342b"/>
    <path d="m8 51-6-2 5 7Z" fill="#eeb03c"/>
    <path d="m14 50 5 5m0-5-5 5" stroke="#2b1a10"/>
@break
@case('feed')
    <ellipse cx="48" cy="65" rx="38" ry="4" fill="#ead9c4" stroke="none"/>
    <path d="M31 19C19 31 16 45 19 57c1 5 4 7 9 7h28c5 0 8-2 9-7 3-12 0-26-12-38Z" fill="#dcb27a"/>
    <path d="M30 8c8 3 16 3 24 0l-2 11H32Z" fill="#c4935a"/>
    <path d="M30 19h24" stroke="#9b292d" stroke-width="4"/>
    <path d="M42 56V35m0 7c-6 0-8-3-8-7 5 0 8 2 8 7Zm0 0c6 0 8-3 8-7-5 0-8 2-8 7Zm0 9c-6 0-8-3-8-7 5 0 8 2 8 7Zm0 0c6 0 8-3 8-7-5 0-8 2-8 7Z" fill="#f3cf6b" stroke="#8a5d1c" stroke-width="1.8"/>
    <path d="M60 64c3-9 9-13 14-13s10 5 13 13Z" fill="#eebf52"/>
    <path d="M70 58h.1M76 56h.1M74 61h.1M80 61h.1M66 62h.1" stroke="#8a5d1c" stroke-width="2.6"/>
@break
@case('water')
    <ellipse cx="48" cy="65" rx="36" ry="4" fill="#ead9c4" stroke="none"/>
    <path d="M22 31C24 2 72 2 74 31" stroke="#7d8a94" stroke-width="3"/>
    <path d="M20 31h56l-6 29a5 5 0 0 1-5 4H31a5 5 0 0 1-5-4Z" fill="#c9d3da"/>
    <path d="m23 45 3 15a5 5 0 0 0 5 4h34a5 5 0 0 0 5-4l3-15Z" fill="#a9b7c1" stroke="none"/>
    <path d="M20 31h56l-6 29a5 5 0 0 1-5 4H31a5 5 0 0 1-5-4Z"/>
    <ellipse cx="48" cy="31" rx="28" ry="7" fill="#58aede"/>
    <path d="M36 31c4-2 8-2 12 0s8 2 12 0" stroke="#fff"/>
    <path d="M48 8c5 6 7 9 7 12a7 7 0 0 1-14 0c0-3 2-6 7-12Z" fill="#58aede" stroke="#1f6c9c"/>
@break
@case('sick')
    <ellipse cx="42" cy="65" rx="34" ry="4" fill="#ead9c4" stroke="none"/>
    <path d="M37 55v9m-5 0h9M49 55v9m-5 0h9" stroke="#d9962b" stroke-width="3"/>
    <path d="M65 42c6 2 10 6 11 11-6 2-12 1-16-3Z" fill="#7a3417"/>
    <path d="M22 41c5-11 16-14 27-11 13 3 21 11 18 19-3 7-12 9-23 9-14 0-25-6-22-17Z" fill="#c9693a"/>
    <path d="M39 42c7-4 17-2 21 5-6 6-17 5-21-5Z" fill="#9c4823"/>
    <path d="M11 33c-3-4 0-7 3-5 1-4 5-3 5 0 4-1 5 2 3 5Z" fill="#d5342b"/>
    <circle cx="18" cy="41" r="10" fill="#c9693a"/>
    <path d="m9 42-6 5 8 1Z" fill="#eeb03c"/>
    <path d="M13 40c2 2 4 2 6 0" stroke="#2b1a10"/>
    <path d="M77 10a4.500 4.500 0 0 1 9 0v20a8 8 0 1 1-9 0Z" fill="#fff"/>
    <circle cx="81.500" cy="36" r="4.500" fill="#d5342b" stroke="none"/>
    <path d="M81.500 35V17" stroke="#d5342b" stroke-width="3"/>
@break
@case('litter')
    <ellipse cx="48" cy="65" rx="42" ry="4" fill="#ead9c4" stroke="none"/>
    <path d="M44 64c4-17 13-26 24-26s19 10 24 26Z" fill="#8a5a33"/>
    <path d="m56 55 6-3m3 8 7-2m-6-10 6 2m5 9 6-4m-7-7 5 3" stroke="#e2b56b"/>
    <path d="M12 26c-5 12-6 25-4 34 1 3 3 4 6 4h26c3 0 5-1 6-4 2-9 1-22-4-34Z" fill="#d8c39a"/>
    <path d="M12 26c3-6 8-9 15-9s12 3 15 9c-8 4-22 4-30 0Z" fill="#8a5a33"/>
    <path d="m20 23 5-3m3 4 6-2" stroke="#e2b56b"/>
    <path d="M70 38 82 8" stroke="#b9793f" stroke-width="4"/>
    <path d="M62 36c5 4 11 6 17 5m-17-5-3 10m11-7-3 10m12-8-3 10" stroke="#6b7680" stroke-width="3"/>
@break
@case('problem')
    <ellipse cx="46" cy="65" rx="40" ry="4" fill="#ead9c4" stroke="none"/>
    <path d="M13 32h58v32H13Z" fill="#f3dfc3"/>
    <path d="M6 34 42 9l36 25Z" fill="#9b292d"/>
    <path d="m50 15-5 7 6 4-4 7" stroke="#fff"/>
    <path d="M20 42h16v11H20ZM28 42v11M20 47.500h16" fill="#fff"/>
    <path d="M44 64V45h12v19" fill="#b9793f"/>
    <path d="M74 35 92 65H56Z" fill="#f6b92f"/>
    <path d="M74 46v8m0 5.500v.1" stroke-width="3.400"/>
@break
@endswitch
</svg>
