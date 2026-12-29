@extends('layouts.app')

@section('title', $screen['title'])

@push('styles')<link rel="stylesheet" href="{{ asset('css/system-admin.css') }}?v={{ filemtime(public_path('css/system-admin.css')) }}">@endpush

@section('content')
    <div class="page-head page-head--split">
        <div>
            <h2>{{ $screen['title'] }}</h2>
            <p>{{ $records->total() }} {{ Str::plural($screen['singular'], $records->total()) }}@if ($search !== '') for "{{ $search }}"@endif</p>
        </div>
        @if ($user->canDo($module, 'create'))
            <a class="btn btn--inline" href="{{ route('hr.records.create', $module) }}">+ Add record</a>
        @endif
    </div>

    @includeWhen($module === 'attendance', 'hr.attendance.tabs', ['view' => 'records'])

    <section class="sys-panel acct acct--stack">
        <form method="GET" action="{{ route('hr.records.index', $module) }}" class="acct__search" role="search">
            @if ($module === 'attendance')<input type="hidden" name="view" value="records">@endif
            <input type="search" name="q" value="{{ $search }}" placeholder="Search name or staff number" aria-label="Search {{ Str::lower($screen['title']) }}">
            <button class="btn btn--quiet btn--small">Search</button>
            @if ($search !== '')<a href="{{ route('hr.records.index', $module === 'attendance' ? ['module' => $module, 'view' => 'records'] : $module) }}">Clear</a>@endif
        </form>

        @if ($records->isEmpty())
            <p class="sys-empty">{{ $search !== '' ? 'Nobody matches this search.' : 'Nothing recorded yet. Add the first '.$screen['singular'].' when it is needed.' }}</p>
        @else
            <div class="sys-scroll"><table>
                <thead><tr><th>Employee</th><th>Date</th><th>Details</th><th>Amount</th><th>Status</th></tr></thead>
                <tbody>
                @foreach ($records as $record)
                    <tr>
                        <td>
                            @if ($user->canAccess('hr'))<a class="staff-name" href="{{ route('employees.show', $record->employee) }}">@else<span class="staff-name">@endif
                                <strong>{{ $record->employee->fullName() }}</strong><small>{{ $record->employee->staff_no }}</small>
                            @if ($user->canAccess('hr'))</a>@else</span>@endif
                        </td>
                        <td data-label="Date">
                            {{ $record->recorded_on->format('j M Y') }}@if ($record->ends_on) to {{ $record->ends_on->format('j M Y') }}@if ($module === 'leave') ({{ $days = (int) $record->recorded_on->diffInDays($record->ends_on) + 1 }} {{ Str::plural('day', $days) }})@endif @endif
                        </td>
                        <td class="record-details" data-label="Details">
                            <span>
                                @if ($record->title)<strong>{{ $record->title }}</strong>@endif
                                @if ($record->provider){{ $record->provider }}. @endif
                                @if ($record->category && $module !== 'attendance'){{ Str::headline($record->category) }}. @endif
                                {{ Str::limit($record->details, 90) }}
                                @if ($module === 'contracts' && $record->attachments->isNotEmpty())
                                    <a href="{{ route('hr.records.attachments.download', [$module, $record, $record->attachments->first()]) }}">View document</a>
                                @endif
                            </span>
                        </td>
                        <td data-label="Amount">{{ $record->amount ? 'UGX '.number_format((float) $record->amount) : 'None' }}</td>
                        <td data-label="Status">
                            @if ($module === 'attendance')
                                @include('hr.attendance.mark', ['mark' => $record->attendanceMark()])
                            @else
                                <span class="status-pill status-pill--{{ $record->status === 'pending' ? 'pending' : 'active' }} acct__status">{{ ucfirst($record->status) }}</span>
                            @endif
                            @if ($record->is_payroll_deduction && $record->status === 'pending' && $user->canDo($module, 'approve'))
                                <form method="POST" action="{{ route('hr.records.approve', [$module, $record]) }}" style="display:inline;">
                                    @csrf
                                    <button class="btn btn--quiet btn--small" type="submit">Approve deduction</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            {{ $records->links() }}
        @endif
    </section>
@endsection
