@extends('layouts.app')

@section('title', 'Employees')

@push('styles')<link rel="stylesheet" href="{{ asset('css/system-admin.css') }}?v={{ filemtime(public_path('css/system-admin.css')) }}">@endpush

@section('content')
@php
    $mayAdd = $user->canDo('hr', 'create');
    $inHrMenu = $user->roles->pluck('code')->push($user->role?->code)->contains('hr-manager');
    $mayEdit = $user->canDo('hr', 'edit');
    $moreFilters = $filters['from'] || $filters['to'];
    $filtered = $filters['q'] || $filters['department'] || $filters['type'] || $moreFilters;
    $tabs = ['active' => ['Active', $counts['active']], 'suspended' => ['Suspended', $counts['suspended']], 'terminated' => ['Left', $counts['terminated']], 'all' => ['Everyone', null]];
@endphp

<div class="page-head page-head--split">
    <div>
        <h2>Staff register</h2>
        <p>Everyone who works or has worked on the farm.</p>
    </div>
    <div class="form-actions">
        {{-- HR has this in the menu; the button is for people who do not. --}}
        @unless ($inHrMenu)<a class="btn btn--quiet btn--inline" href="{{ route('hr.accommodation.index') }}">Staff accommodation</a>@endunless
        @if ($mayAdd)<a class="btn btn--inline" href="{{ route('employees.create') }}">+ Add employee</a>@endif
    </div>
</div>

<nav class="view-switch" aria-label="Staff status" data-keep-link>
    @foreach ($tabs as $key => [$label, $count])
        <a href="{{ route('employees.index', array_filter(['status' => $key, 'q' => $filters['q'], 'department' => $filters['department'], 'type' => $filters['type'], 'from' => $filters['from'], 'to' => $filters['to']])) }}" @if ($filters['status'] === $key) aria-current="page" @endif>{{ $label }}@if ($count !== null) ({{ $count }})@endif</a>
    @endforeach
</nav>

<section class="sys-panel acct acct--stack">
    @if ($filtered)<header><h3>{{ $employees->total() }} {{ Str::plural('person', $employees->total()) }} found</h3></header>@endif

    <form method="GET" action="{{ route('employees.index') }}" class="acct__search staff-filter" role="search">
        <input type="hidden" name="status" value="{{ $filters['status'] }}">
        @if ($filters['type'])<input type="hidden" name="type" value="{{ $filters['type'] }}">@endif
        <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search name, staff number or phone" aria-label="Search staff">
        <select name="department" aria-label="Department">
            <option value="">All departments</option>
            @foreach ($departments as $d)
                <option value="{{ $d->id }}" @selected((int) $filters['department'] === $d->id)>{{ $d->name }}</option>
            @endforeach
        </select>
        <details class="staff-filter__more" @if ($moreFilters) open @endif>
            <summary>Date hired</summary>
            <div><label>From <input type="date" name="from" value="{{ $filters['from'] }}"></label><label>To <input type="date" name="to" value="{{ $filters['to'] }}"></label></div>
        </details>
        <button class="btn btn--quiet btn--small">Search</button>
        @if ($filtered)<a href="{{ route('employees.index', ['status' => $filters['status']]) }}">Clear</a>@endif
    </form>

    @if ($employees->isEmpty())
        <p class="sys-empty">{{ $filtered || $filters['status'] !== 'active' ? 'Nobody matches this list.' : 'The register is empty. Add your first employee to begin.' }}</p>
    @else
        <div class="sys-scroll"><table>
            <thead><tr><th>Name</th><th>Staff no</th><th>Department</th><th>Phone</th><th>Login</th><th><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
            @foreach ($employees as $employee)
                @php $name = $employee->fullName(); @endphp
                <tr>
                    <td><a class="staff-name" href="{{ route('employees.show', $employee) }}"><strong>{{ $name }}</strong><small>{{ $employee->job_title ?: Str::headline($employee->employment_type) }}</small></a>
                        @if ($employee->status !== 'active' || $employee->trashed())<span class="status-pill status-pill--{{ $employee->trashed() ? 'inactive' : 'pending' }} acct__status">{{ $employee->trashed() ? 'Removed' : ($employee->status === 'terminated' ? 'Left' : 'Suspended') }}</span>@endif</td>
                    <td data-label="Staff no">{{ $employee->staff_no ?: 'None' }}</td>
                    <td data-label="Department">{{ $employee->department?->name ?? 'None' }}</td>
                    <td data-label="Phone">{{ $employee->phone ?: 'None' }}</td>
                    <td data-label="Login">@if ($employee->user)<span class="status-pill status-pill--{{ $employee->user->is_active ? 'active' : 'inactive' }} acct__status">{{ $employee->user->is_active ? 'Active' : 'Disabled' }}</span>@else<span class="muted">No login</span>@endif</td>
                    <td><div class="acct__actions">
                        @if ($mayEdit && ! $employee->trashed())<a class="acct__icon" href="{{ route('employees.edit', $employee) }}" title="Edit" aria-label="Edit {{ $name }}"><svg aria-hidden="true"><use href="#i-pencil"></use></svg></a>@endif
                        <a class="btn btn--quiet btn--small" href="{{ route('employees.show', $employee) }}" aria-label="Open {{ $name }}">Open</a>
                    </div></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        {{ $employees->links() }}
    @endif
</section>
@endsection
