{{-- System Administrator's dashboard (App\Services\SystemOverview). --}}
@php
    $icons = ['calendar', 'shield', 'users', 'check-circle', 'alert', 'badge', 'clipboard', 'message'];
    $icons[0] = 'cpu';
@endphp
<div class="sys-dash">
    <div class="page-head sys-dash__head">
        <div>
            <p class="eyebrow">System administration</p>
            <h2>{{ $greeting }}, {{ $user->displayName() }}</h2>
            <p>Is the system running, secure and in use? Sign-ins, accounts and recent changes.</p>
        </div>
        <div class="sys-dash__actions">
            <a class="btn" href="{{ route('executive.index', ['screen' => 'security']) }}">Users &amp; settings</a>
            <a class="btn btn--quiet" href="{{ route('finance.admin.index', ['screen' => 'audit']) }}">Audit trail</a>
        </div>
    </div>

    <div class="sys-cards">
        @foreach ($sys['cards'] as $i => $card)
            <article class="sys-card sys-tone--{{ $card['tone'] }}">
                <header><span>{{ $card['label'] }}</span><svg aria-hidden="true"><use href="#i-{{ $icons[$i] }}"></use></svg></header>
                <strong>{{ $card['value'] }}</strong>
                <small>{{ $card['note'] }}</small>
            </article>
        @endforeach
    </div>

    <div class="sys-grid">
        @include('partials.system-switches')
        <section class="sys-panel">
            <header><h3>Sign-ins · 14 days</h3></header>
            @include('partials.sys-line-chart', ['days' => $sys['use'], 'label' => 'Sign-ins per day'])
        </section>

        <section class="sys-panel">
            <header><h3>Active accounts by role</h3></header>
            @include('partials.sys-ring', ['parts' => $sys['roles'], 'centre' => 'Accounts', 'rest' => 'Other roles'])
        </section>

        <section class="sys-panel">
            <header><h3>Security events</h3></header>
            @if ($sys['security']->isEmpty())
                <p class="sys-empty">No refused sign-ins or resets recorded</p>
            @else
                <div class="sys-scroll"><table>
                    <thead><tr><th>When</th><th>What</th><th>Account</th></tr></thead>
                    <tbody>
                    @foreach ($sys['security'] as $event)
                        <tr><td title="{{ $event->created_at }}">{{ \Illuminate\Support\Carbon::parse($event->created_at)->diffForHumans(short: true) }}</td><td>{{ \App\Services\SystemOverview::SECURITY_EVENTS[$event->event] }}</td><td>{{ $event->username ?: '—' }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>

        <section class="sys-panel">
            <header><h3>Accounts needing attention</h3><a href="{{ route('executive.index', ['screen' => 'security']) }}">Users &amp; settings</a></header>
            @forelse ($sys['attention']->take(6) as $row)
                <div class="sys-row"><div><strong>{{ $row['user']->displayName() }}</strong><small>{{ $row['user']->username }} · {{ $row['user']->role?->name ?? 'No role' }}</small></div><span class="sys-pill">{{ $row['reason'] }}</span></div>
            @empty
                <p class="sys-empty">Every account is active and in use</p>
            @endforelse
            @if ($sys['attention']->count() > 6)<p class="sys-more">And {{ $sys['attention']->count() - 6 }} more.</p>@endif
        </section>

        <section class="sys-panel sys-panel--wide">
            <header><h3>Recent activity</h3><a href="{{ route('finance.admin.index', ['screen' => 'audit']) }}">Full audit trail</a></header>
            <div class="sys-scroll"><table>
                <thead><tr><th>When</th><th>Who</th><th>Role</th><th>What</th></tr></thead>
                <tbody>
                @forelse ($sys['activity'] as $entry)
                    <tr><td title="{{ $entry->created_at }}">{{ \Illuminate\Support\Carbon::parse($entry->created_at)->diffForHumans(short: true) }}</td><td>{{ $entry->user?->displayName() ?? $entry->username ?? 'System' }}</td><td>{{ $entry->user?->role?->name ?? '—' }}</td><td>{{ $entry->description ?: Str::headline($entry->event) }}</td></tr>
                @empty
                    <tr><td colspan="4">Nothing recorded yet.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
    </div>
</div>
