{{-- HR Manager's dashboard (App\Services\HrOverview), in the same style as the System Administrator's. --}}
@push('styles')<link rel="stylesheet" href="{{ asset('css/system-admin.css') }}?v={{ filemtime(public_path('css/system-admin.css')) }}">@endpush
@php $canAdd = $user->canDo('hr', 'create'); @endphp
<div class="sys-dash">
    <div class="page-head sys-dash__head">
        <div>
            <p class="eyebrow">Human resources</p>
            <h2>{{ $greeting }}, {{ $user->firstName() }}</h2>
            <p>Who is at work, what needs your decision and what is coming up. {{ now()->format('l, j F Y') }}.</p>
        </div>
        <div class="sys-dash__actions">
            @if ($canAdd)<a class="btn" href="{{ route('employees.create') }}">Add worker</a>@endif
            <a class="btn btn--quiet" href="{{ route('daily-reports.index') }}">Daily report</a>
        </div>
    </div>

    <div class="sys-cards">
        @foreach ($hr['cards'] as $card)
            <a class="sys-card sys-tone--{{ $card['tone'] }}" href="{{ $card['url'] }}">
                <header><span>{{ $card['label'] }}</span><svg aria-hidden="true"><use href="#i-{{ $card['icon'] }}"></use></svg></header>
                <strong>{{ $card['value'] }}</strong>
                <small>{{ $card['note'] }}</small>
            </a>
        @endforeach
    </div>

    <div class="sys-grid">
        <section class="sys-panel">
            <header><h3>Contracts to renew or close</h3><a href="{{ route('hr.records.index', ['module' => 'contracts']) }}">Contracts</a></header>
            @forelse ($hr['contracts']->take(6) as $row)
                <a class="sys-row" href="{{ route('employees.show', $row['person']) }}"><div><strong>{{ $row['person']->fullName() }}</strong><small>{{ $row['person']->staff_no }} · ends {{ $row['ends']->format('j M Y') }}</small></div><span class="sys-pill {{ $row['days'] < 0 ? 'sys-pill--danger' : '' }}">{{ match (true) { $row['days'] < 0 => abs($row['days']).' '.Str::plural('day', abs($row['days'])).' over', $row['days'] === 0 => 'Ends today', default => $row['days'].' '.Str::plural('day', $row['days']).' left' } }}</span></a>
            @empty
                <p class="sys-empty">No contract ends in the next 30 days</p>
            @endforelse
            @if ($hr['contracts']->count() > 6)<p class="sys-more">And {{ $hr['contracts']->count() - 6 }} more.</p>@endif
        </section>

        <section class="sys-panel">
            <header><h3>On leave today</h3><a href="{{ route('hr.records.index', ['module' => 'leave']) }}">Leave</a></header>
            @forelse ($hr['leave']->take(6) as $record)
                <div class="sys-row"><div><strong>{{ $record->employee->fullName() }}</strong><small>{{ $record->employee->staff_no }} · since {{ $record->recorded_on->format('j M') }}</small></div><span class="sys-pill">{{ $record->ends_on ? 'Until '.$record->ends_on->format('j M') : 'Today only' }}</span></div>
            @empty
                <p class="sys-empty">Nobody is on leave today</p>
            @endforelse
            @if ($hr['leave']->count() > 6)<p class="sys-more">And {{ $hr['leave']->count() - 6 }} more.</p>@endif
        </section>

        <section class="sys-panel">
            <header><h3>Attendance · 14 days</h3></header>
            @include('partials.sys-line-chart', ['days' => $hr['attendance'], 'label' => 'Staff present per day'])
        </section>

        <section class="sys-panel">
            <header><h3>Staff by department</h3></header>
            @if ($hr['departments']->isEmpty())<p class="sys-empty">Nobody is registered yet</p>@else @include('partials.sys-ring', ['parts' => $hr['departments'], 'centre' => 'Staff', 'rest' => 'Other departments'])@endif
        </section>

        <section class="sys-panel">
            <header><h3>Staff files to complete</h3><a href="{{ route('employees.index') }}">All staff</a></header>
            @forelse ($hr['incomplete']->take(5) as $row)
                <a class="sys-row" href="{{ route('employees.show', $row['person']) }}"><div><strong>{{ $row['person']->fullName() }}</strong><small>{{ $row['person']->staff_no }}</small></div><small class="sys-missing">Missing: {{ $row['missing'] }}</small></a>
            @empty
                <p class="sys-empty">Every staff file is complete</p>
            @endforelse
            @if ($hr['incomplete']->count() > 5)<p class="sys-more">And {{ $hr['incomplete']->count() - 5 }} more.</p>@endif
        </section>

        <section class="sys-panel">
            <header><h3>Recently added staff</h3><a href="{{ route('employees.index') }}">All staff</a></header>
            @forelse ($hr['recent']->take(5) as $person)
                <a class="sys-row" href="{{ route('employees.show', $person) }}"><div><strong>{{ $person->fullName() }}</strong><small>{{ $person->job_title ?: ($person->role?->name ?? 'No job role') }} · {{ $person->department?->name ?? 'No department' }}</small></div><small>{{ Str::headline($person->employment_type) }}</small></a>
            @empty
                <p class="sys-empty">Nobody is registered yet</p>
            @endforelse
        </section>

        @if ($hr['seesPay'])
            <section class="sys-panel">
                <header><h3>Latest payroll</h3><a href="{{ route('payroll.index') }}">Payroll</a></header>
                @if ($run = $hr['payroll'])
                    <a class="sys-row" href="{{ route('payroll.show', $run) }}"><div><strong>{{ $run->payroll_number }}</strong><small>{{ $run->period_start->format('j M') }} to {{ $run->period_end->format('j M Y') }}</small></div><span class="sys-pill">{{ Str::headline($run->status) }}</span></a>
                    <div class="sys-row"><small>Net pay</small><strong>@money($run->net_total)</strong></div>
                @else
                    <p class="sys-empty">No payroll yet. Prepare the first one when staff pay details are ready.</p>
                @endif
            </section>
        @endif

        <section class="sys-panel {{ $hr['seesPay'] ? '' : 'sys-panel--wide' }}">
            <header><h3>Recent HR activity</h3></header>
            @forelse ($hr['activity'] as $entry)
                <div class="sys-row"><div><strong>{{ $entry->description ?: Str::headline($entry->event) }}</strong><small>{{ $entry->user?->displayName() ?? $entry->username ?? 'System' }}</small></div><small title="{{ $entry->created_at }}">{{ $entry->created_at->diffForHumans(short: true) }}</small></div>
            @empty
                <p class="sys-empty">Nothing recorded yet</p>
            @endforelse
        </section>
    </div>

    @if ($dash)
        <details class="sys-trends" @if (request()->hasAny(['dash_year', 'dash_quarter', 'dash_month'])) open @endif>
            <summary>Trends and comparison with last year</summary>
            @include('partials.analytics-dashboard')
        </details>
    @endif
</div>
