@extends('layouts.app')
@section('title', 'New litter')
@section('content')
@php
    $n = fn ($bags) => \App\Support\MixedFeedStock::kg((float) $bags);
    $dash = fn ($bags) => $bags ? $n($bags) : '–';
    $date = fn ($day) => \Carbon\Carbon::parse($day)->format('d M Y');
    // Typed values come back only to the form they were typed in.
    $was = fn ($form, $key, $value = null) => old('form') === $form ? old($key) : $value;
@endphp
<div class="page-head page-head--split">
    <div><h2>New litter</h2><p>Husks and wood shavings in bags, from the order to the house.</p></div>
    @if($mayOrder)<div class="form-actions" data-keep-link><a class="btn" href="{{ route('farm-tasks.index') }}">Give laying to someone</a></div>@endif
</div>
@include('operations.litter._tabs', ['tab' => 'new'])

<div class="summary-grid summary-grid--compact">
    @foreach($types as $key => [, $name])<x-stat-card :label="$name.' in the store (bags)'">{{ $n($inStore[$key]) }}</x-stat-card>@endforeach
    <x-stat-card label="Sent to houses, not laid yet">{{ $n($houses->sum(fn ($h) => max(0, $h->unlaid))) }}</x-stat-card>
</div>

@if($mayOrder)
<section class="exec-panel">
    <div class="section-heading"><div><h3>Order new litter</h3><p>Finance approves it, then buys it.</p></div></div>
    <form method="POST" action="{{ route('litter.orders.store') }}">@csrf<input type="hidden" name="form" value="order">
        <div class="form-grid">
            <div class="field"><label for="lo-type">Type</label><select id="lo-type" name="litter_type" required>@foreach($types as $key => [, $name])<option value="{{ $key }}" @selected($was('order', 'litter_type') === $key)>{{ $name }}</option>@endforeach</select></div>
            <div class="field"><label for="lo-bags">Bags</label><input id="lo-bags" type="number" name="bags" min="1" step="1" inputmode="numeric" value="{{ $was('order', 'bags') }}" required></div>
            <div class="field"><label for="lo-needed">Needed on <small>(optional)</small></label><input id="lo-needed" type="date" name="needed_on" min="{{ today()->toDateString() }}" value="{{ $was('order', 'needed_on') }}"></div>
            <div class="field"><label for="lo-notes">Notes <small>(optional)</small></label><input id="lo-notes" name="notes" maxlength="1000" value="{{ $was('order', 'notes') }}"></div>
        </div>
        <div class="form-actions"><button class="btn">Send to Finance</button></div>
    </form>
</section>
@endif

@if($mayIssue)
<section class="exec-panel">
    <div class="section-heading"><div><h3>Send bags to a house</h3><p>The bags leave the store when you save.</p></div></div>
    <form method="POST" action="{{ route('litter.send') }}">@csrf<input type="hidden" name="form" value="send">
        <div class="form-grid">
            <div class="field"><label for="ls-type">Type</label><select id="ls-type" name="litter_type" required>@foreach($types as $key => [, $name])<option value="{{ $key }}" @selected($was('send', 'litter_type') === $key)>{{ $name }} ({{ $n($inStore[$key]) }} in the store)</option>@endforeach</select></div>
            <div class="field"><label for="ls-house">House</label><select id="ls-house" name="poultry_house_id" required><option value="">Choose house</option>@foreach($houseChoices as $house)<option value="{{ $house->id }}" @selected((string) $was('send', 'poultry_house_id') === (string) $house->id)>{{ $house->house_number }}</option>@endforeach</select></div>
            <div class="field"><label for="ls-bags">Bags</label><input id="ls-bags" type="number" name="bags" min="1" step="1" inputmode="numeric" value="{{ $was('send', 'bags') }}" required></div>
            <div class="field"><label for="ls-date">Date</label><input id="ls-date" type="date" name="sent_on" max="{{ today()->toDateString() }}" value="{{ $was('send', 'sent_on', today()->toDateString()) }}" required></div>
        </div>
        <div class="form-actions"><button class="btn">Save bags sent</button></div>
    </form>
</section>
@endif

<section class="exec-panel table-wrap">
    <div class="section-heading"><div><h3>Orders</h3><p>Bags at each step. The oldest bags are counted as leaving the store first.</p></div></div>
    <table class="exec-table"><thead><tr><th>Order</th><th class="num">Ordered</th><th class="num">Bought</th><th class="num">Received</th><th class="num">Sent to houses</th><th class="num">Laid</th><th>Now</th></tr></thead><tbody>
    @forelse($orders as $order)
        <tr>
            <td><strong>{{ $order->number }}</strong> {{ $types[$order->litter_type][1] }}
                <small class="table-sub">{{ $date($order->created_at) }}, {{ $order->orderer }}@if($order->needed_on). Needed {{ $date($order->needed_on) }}@endif</small>
                @if($order->notes)<small class="table-sub">{{ $order->notes }}</small>@endif</td>
            <td class="num">{{ number_format($order->bags) }}</td>
            <td class="num">{{ $dash($order->bought) }}</td>
            <td class="num">{{ $dash($order->received) }}@if($order->short > 0)<small class="table-sub litter-short">{{ $n($order->short) }} missing</small>@endif</td>
            <td class="num">{{ $dash($order->sent) }}@if($order->elsewhere)<small class="table-sub">{{ $n($order->elsewhere) }} elsewhere</small>@endif @if($order->lost)<small class="table-sub litter-short">{{ $n($order->lost) }} lost</small>@endif</td>
            <td class="num">{{ $dash($order->laid) }}</td>
            <td>
                <x-status-pill :status="$order->step[0]" :label="$order->step[1]" />
                @if($order->decision_note)<small class="table-sub">{{ $order->decider }}: {{ $order->decision_note }}</small>@endif
                @if($order->status === 'waiting' && $mayApprove && (int) $order->ordered_by !== auth()->id())
                    <form method="POST" action="{{ route('litter.orders.decide', $order->id) }}" class="litter-decide">@csrf
                        <button class="btn btn--small" name="decision" value="approved">Approve {{ number_format($order->bags) }} bags</button>
                        <details><summary>Refuse</summary><label for="lod-{{ $order->id }}">Why?</label><input id="lod-{{ $order->id }}" name="decision_note" maxlength="1000"><button class="btn btn--quiet btn--small" name="decision" value="rejected">Refuse the order</button></details>
                    </form>
                @endif
                @if($order->status === 'approved' && $mayBuy && $order->bought < $order->bags)
                    <div class="litter-decide"><a class="btn btn--small" href="{{ route('finance.transactions.create', ['litter_order' => $order->id]) }}">Record the purchase</a></div>
                @endif
                @if($mayReceive)
                    @foreach($order->receipts->where('receipt_status', 'pending') as $receipt)
                        <form method="POST" action="{{ route('inventory.receipts.confirm', $receipt->id) }}" class="litter-decide">@csrf
                            <label for="lr-{{ $receipt->id }}">Bags that arrived (bought {{ $n($receipt->bought) }})</label>
                            <input id="lr-{{ $receipt->id }}" type="number" name="quantity_received" min="1" step="1" inputmode="numeric" required>
                            <input type="hidden" name="received_on" value="{{ today()->toDateString() }}"><button class="btn btn--small">Confirm arrival</button>
                        </form>
                    @endforeach
                @endif
                @if($mayOrder && ! $order->bought && in_array($order->status, ['waiting', 'approved'], true))
                    <form method="POST" action="{{ route('litter.orders.cancel', $order->id) }}" class="litter-decide">@csrf<button class="btn btn--quiet btn--small">Cancel order</button></form>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="7">No new litter ordered yet.</td></tr>
    @endforelse
    </tbody></table>
</section>

<section class="exec-panel table-wrap">
    <div class="section-heading"><div><h3>Litter in each house</h3><p>Counted once the supervisor approves the record.</p></div></div>
    <table class="exec-table"><thead><tr><th>House</th><th>Old litter removed</th><th>New litter laid</th><th class="num">Days in use</th><th class="num">Bags laid</th><th class="num">Sent, not laid</th></tr></thead><tbody>
    @forelse($houses as $row)
        <tr>
            <td><strong>{{ $row->house }}</strong></td>
            <td>{{ $row->removed ? $date($row->removed) : '–' }}</td>
            <td>{{ $row->since ? $date($row->since) : ($row->removed ? 'Not yet' : '–') }}@if($row->waiting)<small class="table-sub">{{ $n($row->waiting) }} bags waiting for the supervisor</small>@endif</td>
            <td class="num">{{ $row->days ?? '–' }}</td><td class="num">{{ $dash($row->bags) }}</td>
            <td class="num">@if($row->unlaid < 0)<span class="litter-short">{{ $n(-$row->unlaid) }} more laid than sent</span>@else{{ $dash($row->unlaid) }}@endif</td>
        </tr>
    @empty
        <tr><td colspan="6">No poultry houses yet.</td></tr>
    @endforelse
    </tbody></table>
</section>
@endsection
