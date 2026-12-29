{{-- Old litter going out and new litter coming in, for people who may see both. --}}
@if(\App\Http\Controllers\Operations\LitterController::mayView(auth()->user()) && \App\Http\Controllers\Operations\LitterOrderController::mayView(auth()->user()))
<nav class="litter-tabs" aria-label="Litter" data-keep-link>
    <a href="{{ route('litter.index') }}" @if($tab === 'old') aria-current="page" @endif>Old litter: sold and used</a>
    <a href="{{ route('litter.new') }}" @if($tab === 'new') aria-current="page" @endif>New litter: order to house</a>
</nav>
@endif
