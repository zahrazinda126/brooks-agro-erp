@extends('layouts.app')

@section('title', 'Attendance')

@push('styles')<link rel="stylesheet" href="{{ asset('css/system-admin.css') }}?v={{ filemtime(public_path('css/system-admin.css')) }}">@endpush

@section('content')
@php
    $marks = \App\Models\EmployeeRecord::ATTENDANCE_MARKS;
    $saved = $records->map->attendanceMark();
@endphp
<div class="page-head page-head--split">
    <div>
        <h2>Attendance</h2>
        <p>{{ $day->isToday() ? 'Today, ' : '' }}{{ $day->format('l j F Y') }}</p>
    </div>
    <form method="GET" action="{{ route('hr.records.index', 'attendance') }}" class="att-day">
        <input type="date" name="date" value="{{ $day->toDateString() }}" max="{{ today()->toDateString() }}" aria-label="Day" required>
        <button class="btn btn--quiet btn--small">Open day</button>
    </form>
</div>

@include('hr.attendance.tabs', ['view' => 'sheet'])

<section class="sys-panel acct acct--stack" id="attendanceSheet">
    <p class="att-counts">
        @foreach ($marks as $key => $label)<span>{{ $label }} <strong>{{ $counts[$key] ?? 0 }}</strong></span>@endforeach
        <span>Not marked <strong>{{ $staff->count() - $records->count() }}</strong></span>
    </p>

    @if ($staff->isEmpty())
        <p class="sys-empty">There are no staff to mark for this day.</p>
    @else
        <div class="acct__search staff-filter">
            <input type="search" data-att-search placeholder="Find a name or staff number" aria-label="Find staff on this sheet">
            <select data-att-department aria-label="Department">
                <option value="">All departments</option>
                @foreach ($departments as $name)<option>{{ $name }}</option>@endforeach
            </select>
            @if ($mayMark)<button type="button" class="btn btn--quiet btn--small" data-att-rest>Mark the rest present</button>@endif
        </div>

        {{-- The table sits outside the form so Export to Excel includes it. --}}
        <form method="POST" action="{{ route('hr.attendance.save') }}" id="attendanceForm">
            @csrf
            <input type="hidden" name="date" value="{{ $day->toDateString() }}">
            <input type="hidden" name="was" value="{{ $saved->toJson(JSON_FORCE_OBJECT) }}">
        </form>
            <div class="sys-scroll"><table>
                <thead><tr><th>Name</th><th>Department</th><th>Attendance</th></tr></thead>
                <tbody>
                @foreach ($staff as $person)
                    @php
                        $record = $records->get($person->id);
                        $away = $leave->get($person->id);
                        $mark = $saved->get($person->id);
                        $note = \App\Services\AttendanceRecorder::note($record);
                    @endphp
                    <tr class="att-row" data-find="{{ Str::lower($person->fullName().' '.$person->staff_no) }}" data-department="{{ $person->department?->name }}">
                        <td><span class="staff-name"><strong>{{ $person->fullName() }}</strong><small>{{ $person->staff_no }}{{ $person->job_title ? ' · '.$person->job_title : '' }}</small></span>
                            @if ($away)<small class="att-hint">On leave{{ $away->ends_on ? ' until '.$away->ends_on->format('j M') : ' this day' }}</small>@endif
                            @if ($note)<small class="att-hint">{{ Str::limit($note, 80) }}</small>@endif</td>
                        <td data-label="Department">{{ $person->department?->name ?? 'None' }}</td>
                        <td data-label="Attendance">
                            @if ($mayMark)
                                <span class="att-said">{{ $mark ? $marks[$mark] : 'Not marked' }}</span>
                                <span class="att-marks no-export" role="radiogroup" aria-label="Attendance for {{ $person->fullName() }}">
                                    @foreach ($marks as $key => $label)<label><input type="radio" form="attendanceForm" name="marks[{{ $person->id }}]" value="{{ $key }}" @checked(old('marks.'.$person->id, $mark ?? ($away ? 'leave' : null)) === $key)><span>{{ $label }}</span></label>@endforeach
                                </span>
                            @elseif ($mark)
                                @include('hr.attendance.mark')
                            @else
                                <span class="muted">Not marked</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="sys-empty" data-att-none hidden>Nobody matches.</p>
            @if ($mayMark)
                <div class="att-save"><button class="btn" type="submit" form="attendanceForm">Save attendance</button><span class="muted">Nothing is saved until you press this.</span></div>
            @endif
    @endif
</section>
<script src="{{ asset('js/attendance-sheet.js') }}?v={{ filemtime(public_path('js/attendance-sheet.js')) }}" defer></script>
@endsection
