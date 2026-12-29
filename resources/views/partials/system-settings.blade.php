{{-- The System Administrator's Settings tabs other than Users & roles (App\Services\SystemSettings). --}}
@php $settings = app(\App\Services\SystemSettings::class); @endphp
@if ($tab === 'identity')
    <form method="POST" action="{{ route('system.settings.identity') }}" class="sys-panel sys-form">
        @csrf @method('PUT')
        <h3>Farm identity</h3>
        <p class="sys-switches__intro">Used in the menu, on the sign-in page, and on receipts, printed reports and Excel files, for everyone.</p>
        <div class="sys-fields">
            @foreach (\App\Services\SystemSettings::IDENTITY as $field => $label)
                <div class="field"><label for="farm-{{ $field }}">{{ $label }} @if ($field === 'name')<span class="req">required</span>@endif</label>
                    <input id="farm-{{ $field }}" name="{{ $field }}" type="{{ ['phone' => 'tel', 'email' => 'email'][$field] ?? 'text' }}" value="{{ old($field, config("farm.$field")) }}" maxlength="{{ ['name' => 80, 'phone' => 40][$field] ?? 160 }}" @required($field === 'name')>
                    @error($field)<p class="field-error">{{ $message }}</p>@enderror</div>
            @endforeach
        </div>
        @include('partials.system-settings-reason')
    </form>
@elseif ($tab === 'switches')
    @include('partials.system-switches', ['switches' => app(\App\Services\SystemSwitches::class)->board()])
@elseif ($tab === 'configuration')
    @php $values = $settings->configuration(); $idle = $settings->notInUse(); @endphp
    <form method="POST" action="{{ route('system.settings.configuration') }}" class="sys-panel sys-form sys-gap">
        @csrf @method('PUT')
        <h3>Sign-in and passwords</h3>
        <p class="sys-switches__intro">These rules apply to every account.</p>
        <div class="sys-fields">
            @foreach (\App\Services\SystemSettings::EDITABLE as $key => [$label, $help, $lowest, $highest])
                @php $field = str_replace('.', '_', $key); @endphp
                <div class="field"><label for="{{ $field }}">{{ $label }}</label>
                    <input id="{{ $field }}" name="{{ $field }}" type="number" min="{{ $lowest }}" max="{{ $highest }}" step="1" value="{{ old($field, $values[$key]) }}" required>
                    <p class="field-hint">{{ $help }} From {{ $lowest }} to {{ $highest }}.</p>
                    @error($field)<p class="field-error">{{ $message }}</p>@enderror</div>
            @endforeach
        </div>
        @include('partials.system-settings-reason')
    </form>
    @if ($idle->isNotEmpty())
        <section class="sys-panel">
            <header><h3>Not connected yet ({{ $idle->count() }})</h3></header>
            <p class="sys-switches__intro">These values are on record, but no screen uses them yet, so they cannot be changed here.</p>
            <div class="sys-scroll"><table><thead><tr><th>Setting</th><th>Value on record</th></tr></thead><tbody>
                @foreach ($idle as $item)
                    <tr><td class="sys-wrap">{{ $item->label ?: Str::headline(str_replace('.', ' ', $item->key)) }}</td><td>{{ $item->type === 'bool' ? ($item->value ? 'Yes' : 'No') : ($item->type === 'json' ? implode(', ', (array) json_decode($item->value, true)) : $item->value) }}</td></tr>
                @endforeach
            </tbody></table></div>
        </section>
    @endif
@else
    <section class="sys-panel">
        <header><h3>How the farm numbers things</h3></header>
        <p class="sys-switches__intro">The system gives each number when the record is saved, so nobody types one twice.</p>
        <div class="sys-scroll"><table><thead><tr><th>What</th><th>Format</th><th>Example</th><th>Latest given</th><th>Notes</th></tr></thead><tbody>
            @foreach ($settings->numbering() as [$what, $format, $example, $latest, $note])
                <tr><td>{{ $what }}</td><td>{{ $format }}</td><td class="mono">{{ $example }}</td><td class="mono">{{ $latest ?? 'None yet' }}</td><td>{{ $note }}</td></tr>
            @endforeach
        </tbody></table></div>
    </section>
@endif
