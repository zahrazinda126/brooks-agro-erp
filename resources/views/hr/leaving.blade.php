@extends('layouts.app')
@section('title', $removing ? 'Remove worker' : 'Room and items')
@push('styles')<link rel="stylesheet" href="{{ asset('css/system-admin.css') }}?v={{ filemtime(public_path('css/system-admin.css')) }}">@endpush
@section('content')
<div class="page-head">
    <h2>{{ $removing ? 'Remove '.$employee->fullName() : 'What did '.$employee->first_name.' return?' }}</h2>
    <p>{{ $employee->fullName() }} · {{ $employee->staff_no }}@if($removing). Their login is switched off and they move to the Left list. Their records are kept, and you can bring them back.@endif</p>
</div>
@if($errors->any())<div class="notice notice--alarm">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ $removing ? route('employees.destroy', $employee) : route('employees.leaving.store', $employee) }}" class="issue">@csrf @if($removing)@method('DELETE')@endif
    <section class="sys-panel">
        <header><h3>Room</h3></header>
        <p class="issue__fixed">@if($room)<strong>{{ $room->hostel }}, Room {{ $room->room_number }}</strong>. The bed becomes free when you save.@else{{ $employee->first_name }} has no room.@endif</p>
        @if($askLastDay)
            <div class="issue__last"><div class="field"><label for="left-on">Last day at work</label><input id="left-on" type="date" name="left_on" value="{{ old('left_on', $lastDay) }}" max="{{ today()->toDateString() }}" required></div></div>
        @endif
    </section>

    <section class="sys-panel">
        <header><h3>Items</h3>@if($given->isNotEmpty())<small>Choose what came back.</small>@endif</header>
        @forelse($given as $item)
            <label class="issue__back"><span><strong>{{ (float) $item->quantity }} {{ $item->item_name }}</strong><small>Given {{ \Carbon\Carbon::parse($item->issued_on)->format('j M Y') }}</small></span>
                <select name="returned[{{ $item->id }}]"><option value="">Not returned</option>
                    @foreach(\App\Http\Controllers\HR\WorkerLeavingController::CONDITIONS as $condition)<option value="{{ $condition }}" @selected(old('returned.'.$item->id) === $condition)>Returned, {{ strtolower($condition) }}</option>@endforeach
                </select></label>
        @empty
            <p class="issue__fixed">{{ $employee->first_name }} has nothing to return.</p>
        @endforelse
    </section>
    <div class="form-actions" data-keep-link><button class="btn btn--inline {{ $removing ? 'btn--danger' : '' }}">{{ $removing ? 'Remove worker' : 'Save' }}</button><a class="btn btn--quiet btn--inline" href="{{ route('employees.show', $employee) }}">{{ $removing ? 'Cancel' : 'Not now' }}</a></div>
</form>
@endsection
