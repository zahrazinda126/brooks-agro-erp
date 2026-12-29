<div class="page-head"><p class="eyebrow">System administration</p><h2>Settings</h2><p>Accounts, farm details and system rules. Every change is recorded in the audit trail.</p></div>
<nav class="unit-tabs sys-tabs" aria-label="Settings sections">
    @foreach (['users' => 'Users & roles', 'identity' => 'Farm identity', 'switches' => 'System switches', 'configuration' => 'Configuration', 'numbering' => 'Numbering'] as $key => $label)
        <a class="{{ $tab === $key ? 'active' : '' }}" @if ($tab === $key) aria-current="page" @endif href="{{ $key === 'users' ? route('executive.index', ['screen' => 'security']) : route('executive.index', ['screen' => 'settings', 'tab' => $key]) }}">{{ $label }}</a>
    @endforeach
</nav>
