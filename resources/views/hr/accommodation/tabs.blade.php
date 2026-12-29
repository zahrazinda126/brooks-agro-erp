<nav class="view-switch" aria-label="Accommodation pages">
 <a @if(in_array($view,['rooms','overview','hostels','add-room'],true)) aria-current="page" @endif href="{{ route('hr.accommodation.index',['view'=>'rooms']) }}">Room Register</a>
 <a @if($view==='allocations') aria-current="page" @endif href="{{ route('hr.accommodation.index',['view'=>'allocations']) }}">Worker Allocations</a>
 <a @if($view==='items') aria-current="page" @endif href="{{ route('hr.accommodation.index',['view'=>'items']) }}">Hostel Items</a>
 <a @if($view==='on-farm') aria-current="page" @endif href="{{ route('hr.on-farm') }}">On the farm now</a>
</nav>
