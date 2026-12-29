@extends('layouts.app')
@section('title', 'Room and items')
@push('styles')<link rel="stylesheet" href="{{ asset('css/system-admin.css') }}?v={{ filemtime(public_path('css/system-admin.css')) }}">@endpush
@section('content')
@php($key = 0)
<div class="page-head">
    <h2>{{ $isNew ? 'What was '.$employee->first_name.' given?' : 'Room and items' }}</h2>
    <p>{{ $employee->fullName() }} · {{ $employee->staff_no }}@if($isNew). Registered; this is the last step.@endif</p>
</div>
@if($errors->any())<div class="notice notice--alarm">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ route('employees.issue.store', $employee) }}" class="issue">@csrf
    <section class="sys-panel">
        <header><h3>Room</h3></header>
        @if($room)
            <p class="issue__fixed"><strong>{{ $room->hostel }}, Room {{ $room->room_number }}</strong> since {{ \Carbon\Carbon::parse($room->checked_in_on)->format('j M Y') }}</p>
        @elseif($rooms->isEmpty())
            <p class="issue__fixed">{{ $anyRooms ? 'Every room is full.' : 'No rooms have been added yet.' }} <a href="{{ route('hr.accommodation.index', ['view' => 'rooms']) }}" data-keep-link>Open the room register</a></p>
        @else
            <div class="field"><label for="issue-room">Where will {{ $employee->first_name }} sleep?</label>
                <select id="issue-room" name="staff_hostel_room_id"><option value="">Does not stay on the farm</option>
                    @foreach($rooms as $choice)<option value="{{ $choice->id }}" data-has="{{ $inRooms[$choice->id] ?? '' }}" @selected((string) old('staff_hostel_room_id') === (string) $choice->id)>{{ $choice->hostel }}, Room {{ $choice->room_number }} ({{ $choice->free }} {{ Str::plural('bed', $choice->free) }} free)</option>@endforeach
                </select></div>
            <p class="issue__has" id="issue-has" hidden></p>
        @endif
    </section>

    <section class="sys-panel">
        <header><h3>Items given</h3><small>Enter how many. Leave the rest empty.</small></header>
        @if($given->isNotEmpty())<p class="issue__fixed">Already has: {{ $given->groupBy('item_name')->map(fn ($rows, $name) => (float) $rows->sum('quantity').' '.$name)->join(', ') }}</p>@endif
        @foreach($items as $group => $names)
            <h4 class="issue__group">{{ $group }}</h4>
            <div class="issue__items">
                @foreach($names as $name)
                    <label><span>{{ $name }}</span><input type="number" name="given[{{ $key }}]" value="{{ old('given.'.$key) }}" min="0" max="1000" step="1" inputmode="numeric"></label>
                    @php($key++)
                @endforeach
            </div>
        @endforeach
        <h4 class="issue__group">Anything else</h4>
        @foreach([0, 1] as $row)
            <div class="issue__other"><input name="other[{{ $row }}][name]" value="{{ old("other.$row.name") }}" maxlength="120" placeholder="e.g. Torch" aria-label="Other item"><input type="number" name="other[{{ $row }}][quantity]" value="{{ old("other.$row.quantity") }}" min="1" max="1000" step="1" inputmode="numeric" placeholder="0" aria-label="How many"></div>
        @endforeach
        <div class="issue__last">
            <div class="field"><label for="issue-date">Date given</label><input id="issue-date" type="date" name="given_on" value="{{ old('given_on', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required></div>
            <div class="field"><label for="issue-notes">Notes <small>(optional)</small></label><input id="issue-notes" name="notes" value="{{ old('notes') }}" maxlength="1000" placeholder="e.g. mattress is old"></div>
        </div>
    </section>
    <div class="form-actions" data-keep-link><button class="btn btn--inline">Save</button><a class="btn btn--quiet btn--inline" href="{{ route('employees.show', $employee) }}">{{ $isNew ? 'Skip for now' : 'Cancel' }}</a></div>
</form>
<script>
(function () {
    var room = document.getElementById('issue-room'), has = document.getElementById('issue-has');
    if (!room || !has) return;
    function show() {
        var items = room.selectedOptions[0].dataset.has;
        has.hidden = !room.value;
        has.textContent = items ? 'Already in this room: ' + items : 'Nothing is recorded in this room yet.';
    }
    room.addEventListener('change', show); show();
})();
</script>
@endsection
