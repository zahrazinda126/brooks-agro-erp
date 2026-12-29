@extends('layouts.app')
@section('title', 'Litter')
@section('content')
@php
    $n = fn ($bags) => \App\Support\MixedFeedStock::kg((float) $bags);
    $pill = ['waiting' => 'pending', 'confirmed' => 'approved', 'returned' => 'rejected', 'cancelled' => 'inactive'];
    $period = \Carbon\Carbon::parse($from)->format('d M Y').' – '.\Carbon\Carbon::parse($to)->format('d M Y');
    $viewer = auth()->user();
@endphp
<div class="page-head page-head--split">
    <div><h2>Litter</h2><p>Poultry litter in bags: collected from the houses, sold, and used by the farm.</p></div>
    <div class="form-actions" data-keep-link>
        @if($mayRecord)<a class="btn" href="{{ route('sales.index', ['screen' => 'sale']) }}">Record a sale</a>@endif
        @if($mayAssign)<a class="btn" href="{{ route('farm-tasks.index') }}">Give collection to someone</a>@endif
    </div>
</div>
@include('operations.litter._tabs', ['tab' => 'old'])

<div class="summary-grid summary-grid--compact">
    <x-stat-card label="Bags in stock now">{{ $n($balance) }}</x-stat-card>
    <x-stat-card label="Collected in these dates">{{ $n($totals['collected']) }}</x-stat-card>
    <x-stat-card label="Sold in these dates">{{ $n($totals['sold']) }}</x-stat-card>
    <x-stat-card label="Used by the farm in these dates">{{ $n($totals['used']) }}</x-stat-card>
</div>

<form class="card filter-row-card" method="GET"><div class="filter-row">
    <div class="field"><label for="li-from">From</label><input id="li-from" type="date" name="from" value="{{ $from }}"></div>
    <div class="field"><label for="li-to">To</label><input id="li-to" type="date" name="to" value="{{ $to }}"></div>
    <div class="filter-row__actions"><button class="btn btn--small">Apply</button></div>
</div></form>

@if($mayRecord)
<section class="exec-panel">
    <div class="section-heading"><div><h3>Bags used by the farm</h3><p>The agronomist or the Production Manager then confirms they arrived.</p></div></div>
    @include('operations.litter._use_form', ['use' => null])
</section>
@endif

<section class="exec-panel table-wrap">
    <div class="section-heading"><div><h3>Used by the farm</h3><p>{{ $period }}, and any still waiting.</p></div></div>
    <table class="exec-table"><thead><tr><th>Date</th><th>Where</th><th class="num">Bags</th><th>Taken by</th><th>Recorded by</th><th>Status</th></tr></thead><tbody>
    @forelse($uses as $use)
        <tr>
            <td>{{ \Carbon\Carbon::parse($use->used_on)->format('d M Y') }}</td>
            <td>{{ $use->place }}@if($use->notes)<small class="table-sub">{{ $use->notes }}</small>@endif</td>
            <td class="num">{{ number_format($use->bags) }}</td><td>{{ $use->taken_by }}</td><td>{{ $use->recorder }}</td>
            <td>
                <x-status-pill :status="$pill[$use->status]" :label="\App\Http\Controllers\Operations\LitterController::STATUSES[$use->status]" />
                @if($use->status !== 'waiting' && $use->decider)<small class="table-sub">{{ $use->decider }}@if($use->decision_note): {{ $use->decision_note }}@endif</small>@endif
                @if($use->status === 'waiting' && \App\Http\Controllers\Operations\LitterController::mayConfirm($viewer, $use))
                    <form method="POST" action="{{ route('litter.decide', $use->id) }}" class="litter-decide">@csrf
                        <button class="btn btn--small" name="decision" value="confirmed">Confirm {{ $use->bags }} bags arrived</button>
                        <details><summary>Something is wrong</summary>
                            <label for="ld-{{ $use->id }}">What is wrong?</label><input id="ld-{{ $use->id }}" name="decision_note" maxlength="1000" placeholder="e.g. only 8 bags arrived">
                            <button class="btn btn--quiet btn--small" name="decision" value="returned">Send back to Sales</button>
                        </details>
                    </form>
                @endif
                @if($use->status === 'returned' && $mayRecord)
                    <details class="litter-decide" @if((string) old('form') === (string) $use->id) open @endif><summary>Correct or cancel</summary>
                        @include('operations.litter._use_form', ['use' => $use])
                        <form method="POST" action="{{ route('litter.cancel', $use->id) }}">@csrf<button class="btn btn--quiet btn--small">Cancel it: the bags never left</button></form>
                    </details>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="6">No bags used by the farm in these dates.</td></tr>
    @endforelse
    </tbody></table>
</section>

<section class="exec-panel table-wrap">
    <div class="section-heading"><div><h3>Collected by house</h3><p>{{ $period }}. Bags count in stock once the supervisor approves them.</p></div></div>
    <table class="exec-table"><thead><tr><th>House</th><th class="num">Bags approved</th><th class="num">Waiting for the supervisor</th><th class="num">Weight (kg), where given</th></tr></thead><tbody>
    @forelse($houses as $row)
        <tr><td><strong>{{ $row['house'] }}</strong></td><td class="num">{{ $n($row['bags']) }}</td><td class="num">{{ $row['waiting'] ? $n($row['waiting']) : '–' }}</td><td class="num">{{ $row['weight'] ? $n($row['weight']) : '–' }}</td></tr>
    @empty
        <tr><td colspan="4">No litter collected in these dates.</td></tr>
    @endforelse
    </tbody></table>
</section>
@endsection
