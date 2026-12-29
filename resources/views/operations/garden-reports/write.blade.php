@extends('layouts.app')
@section('title', 'Write garden report')
@section('content')
<div class="page-head page-head--split">
    <div><p class="eyebrow">Garden</p><h1>{{ \App\Models\GardenReport::TYPES[$type] }} report: {{ \App\Models\GardenReport::periodName($type, $start) }}</h1><p>Goes to the Production Manager for checking.</p></div>
    <a class="btn btn--quiet" href="{{ route('garden-reports.index') }}">All reports</a>
</div>
@if($report?->status === 'returned')<div class="notice"><strong>Returned for correction:</strong> {{ $report->review_note }}</div>@endif

<form class="card filter-row-card" method="GET"><div class="filter-row">
    <div class="field"><label for="gw-type">Report</label><select id="gw-type" name="type">@foreach(\App\Models\GardenReport::TYPES as $key => $label)<option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>@endforeach</select></div>
    <div class="field"><label for="gw-date">Any date in the period</label><input id="gw-date" type="date" name="date" max="{{ today()->toDateString() }}" value="{{ min($start->toDateString(), today()->toDateString()) }}"></div>
    <div class="filter-row__actions"><button class="btn btn--small btn--quiet">Open</button></div>
</div></form>

@include('operations.garden-reports._figures')

<form method="POST" action="{{ route('garden-reports.save') }}" class="exec-panel">@csrf
    <input type="hidden" name="type" value="{{ $type }}"><input type="hidden" name="date" value="{{ $start->toDateString() }}">
    <div class="form-grid">
        <div class="field field--wide"><label for="gw-summary">Summary <span class="req">*</span></label><textarea id="gw-summary" name="summary" required>{{ old('summary', $report?->summary) }}</textarea></div>
        <div class="field field--wide"><label for="gw-activities">Activities and results</label><textarea id="gw-activities" name="activities">{{ old('activities', $report?->activities) }}</textarea></div>
        <div class="field"><label for="gw-challenges">Challenges</label><textarea id="gw-challenges" name="challenges">{{ old('challenges', $report?->challenges) }}</textarea></div>
        <div class="field"><label for="gw-recommendations">Recommendations</label><textarea id="gw-recommendations" name="recommendations">{{ old('recommendations', $report?->recommendations) }}</textarea></div>
    </div>
    @unless($maySend)<p class="muted">You can send this report from {{ $end->format('d M Y') }}, the last day of the period.</p>@endunless
    <div class="form-actions"><button class="btn btn--quiet" name="action" value="draft">Save draft</button>@if($maySend)<button class="btn" name="action" value="send">Send to Production Manager</button>@endif</div>
</form>
@endsection
