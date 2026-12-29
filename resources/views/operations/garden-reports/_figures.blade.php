@php $amount = fn ($r) => rtrim(rtrim(number_format($r->quantity, 2), '0'), '.').' '.$r->unit; @endphp
<section class="exec-panel table-wrap">
    <div class="section-heading"><div><h3>Garden figures</h3><p>From checked garden records.@if($figures['waiting']) {{ $figures['waiting'] }} more {{ $figures['waiting'] === 1 ? 'record is' : 'records are' }} waiting for a check and not counted.@endif</p></div></div>
    <table class="exec-table"><tbody>
        <tr><th scope="row">Work recorded</th><td>{{ $figures['work']->map(fn ($n, $label) => $label.': '.$n)->join(' · ') ?: 'None' }}</td></tr>
        <tr><th scope="row">Gardens</th><td>{{ $figures['gardens']->map(fn ($n, $garden) => $garden.': '.$n.' '.($n === 1 ? 'record' : 'records'))->join(' · ') ?: 'None' }}</td></tr>
        <tr><th scope="row">Harvest</th><td>{{ $figures['harvest']->map(fn ($r) => $r->name.': '.$amount($r))->join(' · ') ?: 'None' }}</td></tr>
        <tr><th scope="row">Crop losses</th><td>{{ $figures['losses']->map(fn ($r) => $r->name.': '.$amount($r))->join(' · ') ?: 'None' }}</td></tr>
        <tr><th scope="row">Inputs cost</th><td>UGX {{ number_format($figures['inputs']) }}</td></tr>
        <tr><th scope="row">Produce sales</th><td>UGX {{ number_format($figures['sales']) }}</td></tr>
    </tbody></table>
</section>
