{{-- Bags the farm used. $use = a record being corrected, or null for a new one. --}}
@php
    $id = $use->id ?? 'new';
    // Typed values come back only to the form they were typed in.
    $was = fn (string $key, $value = null) => (string) old('form') === (string) $id ? old($key) : $value;
    $garden = $was('garden', $use ? ($use->garden_location_id ?? 'other') : null);
@endphp
<form method="POST" action="{{ $use ? route('litter.update', $use->id) : route('litter.store') }}">
    @csrf @if($use) @method('PUT') @endif
    <input type="hidden" name="form" value="{{ $id }}">
    <div class="form-grid">
        <div class="field"><label for="lu-date-{{ $id }}">Date</label><input id="lu-date-{{ $id }}" type="date" name="used_on" value="{{ $was('used_on', $use ? substr($use->used_on, 0, 10) : today()->toDateString()) }}" max="{{ today()->toDateString() }}" required></div>
        <div class="field"><label for="lu-bags-{{ $id }}">Bags</label><input id="lu-bags-{{ $id }}" type="number" name="bags" min="1" step="1" inputmode="numeric" value="{{ $was('bags', $use->bags ?? null) }}" required></div>
        <div class="field"><label for="lu-garden-{{ $id }}">Where it went</label><select id="lu-garden-{{ $id }}" name="garden" required><option value="">Choose</option>
            @foreach($gardens as $place)<option value="{{ $place->id }}" @selected((string) $garden === (string) $place->id)>{{ $place->name }}</option>@endforeach
            <option value="other" @selected($garden === 'other')>Somewhere else</option></select></div>
        <div class="field"><label for="lu-other-{{ $id }}">If somewhere else, where?</label><input id="lu-other-{{ $id }}" name="other_place" maxlength="160" value="{{ $was('other_place', $use && ! $use->garden_location_id ? $use->place : null) }}"></div>
        <div class="field"><label for="lu-by-{{ $id }}">Taken by</label><input id="lu-by-{{ $id }}" name="taken_by" maxlength="160" value="{{ $was('taken_by', $use->taken_by ?? null) }}" required></div>
        <div class="field"><label for="lu-notes-{{ $id }}">Notes <small>(optional)</small></label><input id="lu-notes-{{ $id }}" name="notes" maxlength="1000" value="{{ $was('notes', $use->notes ?? null) }}"></div>
    </div>
    <div class="form-actions"><button class="btn">{{ $use ? 'Save correction' : 'Save bags used' }}</button></div>
</form>
