@php $withoutLogin = \App\Models\Employee::with(['department', 'role'])->where('status', 'active')->whereDoesntHave('user')->orderBy('first_name')->get(); @endphp
<section class="sys-panel sys-gap" id="staff-without-account">
    <header><h3>Staff without an account ({{ $withoutLogin->count() }})</h3><a href="{{ route('employees.index') }}">All employees</a></header>
    <p class="sys-switches__intro">Active staff on the HR list. HR records the person first; open their account here. Staff who never use the system do not need one.</p>
    @if ($withoutLogin->isEmpty())
        <p class="sys-empty">Every active staff member has an account</p>
    @else
        <div class="sys-people" tabindex="0" role="region" aria-label="Staff without an account">
            @foreach ($withoutLogin as $person)
                <div class="sys-row"><div><strong>{{ $person->fullName() }}</strong><small>{{ $person->staff_no ?: 'No staff number' }} · {{ $person->role?->name ?? 'No job role' }} · {{ $person->department?->name ?? 'No department' }}</small></div><a class="btn btn--quiet btn--small" href="{{ route('employees.account.create', $person) }}">Open account</a></div>
            @endforeach
        </div>
    @endif
</section>
