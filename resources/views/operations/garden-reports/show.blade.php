@extends('layouts.app')
@section('title', $report->title())
@section('content')
<x-report-header eyebrow="Garden" :title="$report->title()" description="Written by the agronomist for the Production Manager." :period="$report->period_start->format('d M Y').' – '.$report->period_end->format('d M Y')" :status="\App\Models\GardenReport::STATUSES[$report->status]"><x-slot:actions><a class="btn btn--quiet" href="{{ route('garden-reports.index', ['from' => $report->period_start->toDateString(), 'to' => $report->period_end->toDateString()]) }}">All reports</a>@if($mayEdit)<a class="btn" href="{{ route('garden-reports.write', ['type' => $report->period_type, 'date' => $report->period_start->toDateString()]) }}">Edit</a>@endif<button class="btn btn--quiet" type="button" onclick="window.print()">Print</button></x-slot:actions></x-report-header>

<section class="exec-panel">
    <p class="muted">{{ $report->preparer?->displayName() }}@if($report->submitted_at) · sent {{ $report->submitted_at->format('d M Y, H:i') }}@endif</p>
    @foreach(['summary' => 'Summary', 'activities' => 'Activities and results', 'challenges' => 'Challenges', 'recommendations' => 'Recommendations'] as $field => $label)
        @if($report->$field)<h3>{{ $label }}</h3><p class="u-pre-line">{{ $report->$field }}</p>@endif
    @endforeach
    @if($report->reviewed_at && in_array($report->status, ['accepted', 'returned'], true))<div class="notice {{ $report->status === 'accepted' ? 'notice--ok' : '' }}"><strong>{{ $report->status === 'accepted' ? 'Accepted' : 'Returned' }} by {{ $report->reviewer?->displayName() }}, {{ $report->reviewed_at->format('d M Y, H:i') }}</strong>@if($report->review_note)<br>{{ $report->review_note }}@endif</div>@endif
</section>

@include('operations.garden-reports._figures')

@if($mayReview)
<form method="POST" action="{{ route('garden-reports.review', $report) }}" class="exec-panel no-print">@csrf
    <h3>Your check</h3>
    <div class="field"><label for="gs-note">Comment (needed when returning)</label><textarea id="gs-note" name="review_note">{{ old('review_note') }}</textarea></div>
    <div class="form-actions"><button class="btn btn--quiet" name="decision" value="return">Return for correction</button><button class="btn" name="decision" value="accept">Accept</button></div>
</form>
@endif
@endsection
