{{-- On/off switches (App\Services\SystemSwitches). --}}
@php $offCount = $switches->sum(fn ($group) => $group['rows']->where('on', false)->count()); @endphp
<section class="sys-panel sys-panel--wide" id="switches">
    <header><h3>System switches · {{ $offCount ? $offCount.' switched off' : 'all on' }}</h3></header>
    <p class="sys-switches__intro">Switch a role, department or module off and its pages, menu links and changes are refused until you switch it back on. Nothing is deleted, and figures already recorded still count in totals. The System Administrator, Users, Settings and the audit trail always stay on. Every change is in the audit trail.</p>
    <div class="sys-switches">
        @foreach ($switches as $kind => $group)
            <div>
                <h4>{{ $group['title'] }}</h4>
                <p>{{ $group['note'] }}</p>
                <div class="sys-switches__list" tabindex="0" role="region" aria-label="{{ $group['title'] }}">
                    @foreach ($group['rows'] as $row)
                        @php
                            $warning = $row['on'] ? 'Switch off '.$row['name'].'?'.match (true) {
                                $kind === 'module' => ' Its pages will close for everyone.',
                                $row['people'] > 0 => ' '.$row['people'].' '.Str::plural('account', $row['people']).' will be signed out and cannot sign in until it is on again.',
                                default => '',
                            } : '';
                        @endphp
                        <form method="POST" action="{{ route('system.switches.update', [$kind, $row['code']]) }}" class="sys-switch {{ $row['on'] ? '' : 'is-off' }}" @if ($warning) data-warning="{{ $warning }}" onsubmit="return confirm(this.dataset.warning)" @endif>
                            @csrf @method('PUT')
                            <input type="hidden" name="on" value="{{ $row['on'] ? 0 : 1 }}">
                            <div><strong>{{ $row['name'] }}</strong><small>{{ $row['locked'] ? 'Always on' : ($row['on'] ? 'On' : 'Off') }}@if ($row['people']) · {{ $row['people'] }} {{ Str::plural('account', $row['people']) }}@endif</small></div>
                            <button type="submit" class="sys-toggle" role="switch" aria-checked="{{ $row['on'] ? 'true' : 'false' }}" aria-label="{{ $row['name'] }}" @disabled($row['locked'])></button>
                        </form>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>
</section>
