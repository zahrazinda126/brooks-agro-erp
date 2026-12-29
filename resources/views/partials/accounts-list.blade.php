{{-- Settings › Users & roles: every login, laid out as in Farm Hub. Only the System Administrator gets the actions. --}}
@php
    $mayManage = $user->isSystemAdministrator();
    $accounts = $data['accounts'];
    $staffWaiting = $onlyAdmin && \App\Models\Employee::where('status', 'active')->whereDoesntHave('user')->exists();
@endphp
@unless($mayManage)@push('styles')<link rel="stylesheet" href="{{ asset('css/system-admin.css') }}?v={{ filemtime(public_path('css/system-admin.css')) }}">@endpush @endunless
<div class="sys-cards">
    @foreach([['Active accounts', 'active', 'check-circle', 'ok'], ['Disabled accounts', 'inactive', 'lock', 'danger'], ['Never signed in', 'never', 'calendar', 'warn'], ['Roles in use', 'roles', 'badge', 'info']] as [$label, $key, $icon, $tone])
        <article class="sys-card sys-tone--{{ $tone }}"><header><span>{{ $label }}</span><svg aria-hidden="true"><use href="#i-{{ $icon }}"></use></svg></header><strong>{{ $data['counts'][$key] }}</strong></article>
    @endforeach
</div>
<section class="sys-panel sys-gap acct" id="accounts">
    <header>
        <h3>Accounts ({{ $accounts->total() }})</h3>
        <div class="acct__head">
            @if($user->roles->pluck('code')->push($user->role?->code)->contains('director'))<a class="btn btn--quiet btn--small" href="{{ route('executive.index', ['screen' => 'permissions']) }}">Role permissions</a>@endif
            @if($mayManage)<a class="btn btn--small" href="{{ $staffWaiting ? '#staff-without-account' : route('employees.create') }}">+ New account</a>@endif
        </div>
    </header>
    <form method="GET" action="{{ route('executive.index', ['screen' => 'security']) }}" class="acct__search" role="search">
        <input type="search" name="q" value="{{ $data['term'] }}" maxlength="80" placeholder="Search name, username or ID" aria-label="Search accounts">
        <button class="btn btn--quiet btn--small">Search</button>
        @if($data['term'] !== '')<a href="{{ route('executive.index', ['screen' => 'security']) }}">Clear</a>@endif
    </form>
    <div class="sys-scroll"><table>
        <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Department</th><th>Status</th><th>Last login</th>@if($mayManage)<th><span class="sr-only">Actions</span></th>@endif</tr></thead>
        <tbody>
        @forelse($accounts as $account)
            @php [$status, $tone] = $account->accountStatus(); $name = $account->displayName(); $isMe = $account->id === $user->id; @endphp
            <tr>
                <td><strong>{{ $name }}</strong></td>
                <td>{{ $account->username }}</td>
                <td>{{ $account->role?->name ?? 'No role' }}</td>
                <td>{{ $account->department?->name ?? 'None' }}</td>
                <td><span class="status-pill status-pill--{{ $tone }} acct__status">{{ $status }}</span></td>
                <td class="acct__when">{{ $account->last_login_at?->format('d M Y · H:i') ?? 'Never' }}</td>
                @if($mayManage)
                <td><div class="acct__actions">
                    @if($isMe)
                        <a class="acct__icon" href="{{ route('account.edit') }}" title="Edit your account" aria-label="Edit your account"><svg aria-hidden="true"><use href="#i-pencil"></use></svg></a>
                        <span class="muted">You</span>
                    @else
                        @if($account->employee && ! $account->employee->trashed())<a class="acct__icon" href="{{ route('employees.account.edit', $account->employee) }}" title="Edit login" aria-label="Edit {{ $name }}'s login"><svg aria-hidden="true"><use href="#i-pencil"></use></svg></a>@endif
                        <form method="POST" action="{{ route('executive.accounts.reset-password', $account) }}" onsubmit="return confirm('Reset this password? The current one stops working immediately.')">@csrf<button class="acct__icon" title="Reset password" aria-label="Reset {{ $name }}'s password"><svg aria-hidden="true"><use href="#i-key"></use></svg></button></form>
                        <form method="POST" action="{{ route('executive.accounts.toggle', $account) }}" @if($account->is_active) onsubmit="return confirm('Deactivate this login? They will be signed out.')" @endif>@csrf<button class="btn btn--quiet btn--small acct__toggle">{{ $account->is_active ? 'Deactivate' : 'Activate' }}</button></form>
                    @endif
                </div></td>
                @endif
            </tr>
        @empty
            <tr><td colspan="7">No account matches “{{ $data['term'] }}”.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $accounts->fragment('accounts')->links() }}
</section>
@if($onlyAdmin)@include('partials.staff-without-account')@endif
