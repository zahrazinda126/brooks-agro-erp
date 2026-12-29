<nav class="view-switch" aria-label="Attendance pages" data-keep-link>
    <a href="{{ route('hr.records.index', 'attendance') }}" @if ($view === 'sheet') aria-current="page" @endif>Daily sheet</a>
    <a href="{{ route('hr.records.index', ['module' => 'attendance', 'view' => 'records']) }}" @if ($view === 'records') aria-current="page" @endif>All records</a>
</nav>
