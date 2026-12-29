@extends('layouts.app')
@section('title', 'Agronomist reports')
@section('content')
@php $pill = ['draft' => 'pending', 'submitted' => 'pending', 'returned' => 'rejected', 'accepted' => 'approved']; @endphp
<div class="page-head page-head--split">
    <div><p class="eyebrow">Garden</p><h1>Agronomist reports</h1><p>Daily, monthly and quarterly reports, with the garden's figures for any dates.</p></div>
    @if($mayWrite)<div class="form-actions">@foreach(\App\Models\GardenReport::TYPES as $key => $label)<a class="btn {{ $key === 'daily' ? '' : 'btn--quiet' }}" href="{{ route('garden-reports.write', ['type' => $key]) }}">Write {{ strtolower($label) }}</a>@endforeach</div>@endif
</div>

@if($waiting->isNotEmpty())
<div class="notice"><strong>Waiting for your check:</strong>
    @foreach($waiting as $report)<a href="{{ route('garden-reports.show', $report) }}">{{ $report->title() }}</a>@if(! $loop->last), @endif @endforeach
</div>
@endif

<form class="card filter-row-card" method="GET"><div class="filter-row">
    <div class="field"><label for="gr-from">From</label><input id="gr-from" type="date" name="from" value="{{ $from->toDateString() }}"></div>
    <div class="field"><label for="gr-to">To</label><input id="gr-to" type="date" name="to" value="{{ $to->toDateString() }}"></div>
    <div class="field"><label for="gr-type">Report</label><select id="gr-type" name="type"><option value="">All</option>@foreach(\App\Models\GardenReport::TYPES as $key => $label)<option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>@endforeach</select></div>
    <div class="filter-row__actions"><button class="btn btn--small">Apply</button></div>
</div></form>

@include('operations.garden-reports._figures')

<section class="exec-panel table-wrap">
    <div class="section-heading"><div><h3>Written reports</h3><p>Every report covering any part of {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}.</p></div></div>
    <table class="exec-table"><thead><tr><th>Period</th><th>Report</th><th>Summary</th><th>Written by</th><th>Status</th></tr></thead><tbody>
    @forelse($reports as $report)
        <tr>
            <td><a href="{{ $mayWrite && $report->isEditable() ? route('garden-reports.write', ['type' => $report->period_type, 'date' => $report->period_start->toDateString()]) : route('garden-reports.show', $report) }}"><strong>{{ \App\Models\GardenReport::periodName($report->period_type, $report->period_start) }}</strong></a></td>
            <td>{{ \App\Models\GardenReport::TYPES[$report->period_type] }}</td>
            <td>{{ Str::limit($report->summary, 120) }}</td>
            <td>{{ $report->preparer?->displayName() }}</td>
            <td><x-status-pill :status="$pill[$report->status]" :label="\App\Models\GardenReport::STATUSES[$report->status]" /></td>
        </tr>
    @empty
        <tr><td colspan="5">No written reports for these dates.</td></tr>
    @endforelse
    </tbody></table>
    {{ $reports->links() }}
</section>
@endsection
