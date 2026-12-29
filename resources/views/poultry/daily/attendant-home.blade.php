@extends('layouts.app')

@section('title', 'My Work')

@section('content')
@php
    // job => [name, Luganda name, permission (null = anyone who may record for a house), unit after the day's total]
    $jobs = [
        'feed' => ['Feeds given', 'Emmere', 'feed-consumption', 'kg'],
        'water' => ['Water', 'Amazzi', null, 'litres'],
        'deaths' => ['Dead birds', 'Ezifudde', 'mortality-entry', 'birds'],
        'eggs' => ['Eggs collected', 'Amagi', 'egg-entry', 'eggs'],
        'sick' => ['Sick birds', 'Enkoko endwadde', null, 'birds'],
        'litter' => ['Litter', 'Kasasiro', null, 'bags'],
        'problem' => ['Problem or other business', 'Ekizibu', null, 'reported'],
    ];
    $mayReport = \App\Http\Controllers\Poultry\HouseReportController::mayReport($user);
    $jobs = array_filter($jobs, fn ($job) => $job[2] ? $user->canDo($job[2], 'create') : $mayReport);
    $isToday = $day->isToday();
    $number = fn ($value) => \App\Support\MixedFeedStock::kg((float) $value); // 1,250 or 12.5
    $shown = fn ($value) => $value === null ? '–' : $number($value);
    $clock = fn ($time) => \Illuminate\Support\Carbon::parse($time)->format('g:i A');
    $link = fn ($date, $house = null) => route('daily.index', array_filter([
        'house' => $house ?? $selectedHouse?->id, 'day' => $date->isToday() ? null : $date->toDateString(),
    ]));
@endphp

<div class="pday">
    <header class="pday-head">
        <div class="pday-date">
            <div>
                <h2>{{ $isToday ? 'Today' : $day->format('l') }}</h2>
                <p>{{ $day->format($day->isCurrentYear() ? 'l j F' : 'l j F Y') }}</p>
            </div>
            <nav class="pday-steps" aria-label="Change day">
                <a href="{{ $link($day->copy()->subDay()) }}" aria-label="Day before"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg></a>
                @if($isToday)
                    <span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m9 5 7 7-7 7"/></svg></span>
                @else
                    <a href="{{ $link($day->copy()->addDay()) }}" aria-label="Day after"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></a>
                @endif
            </nav>
        </div>
        @if($houseChoices->isNotEmpty())
            <nav class="pday-houses" aria-label="My houses">
                @foreach($houseChoices as $house)
                    <a href="{{ $link($day, $house->id) }}" @if($house->id === $selectedHouse->id) aria-current="page" @endif>{{ $house->house_number }}</a>
                @endforeach
            </nav>
        @endif
    </header>

    @if(session('done'))
        <p class="pday-saved" role="status"><strong>Saved:</strong> {{ session('done.what') }}, {{ session('done.where') }}. {{ session('done.note') }}</p>
    @endif

    @unless($selectedHouse)
        <p class="pday-notice" id="house-required" tabindex="-1"><svg aria-hidden="true"><use href="#i-home"></use></svg><span><strong>No house assigned yet.</strong> Ask your supervisor to assign you to a poultry house, then you can record.</span></p>
    @endunless

    <section aria-labelledby="pday-add">
        <div class="pday-title">
            <h3 id="pday-add">{{ $isToday ? 'Add to this day' : 'Recorded on this day' }}</h3>
            @if($isToday && $selectedHouse)
                <span>{{ number_format($selectedHouse->bird_quantity) }} birds in {{ $selectedHouse->house_number }}</span>
            @elseif(! $isToday)
                <a href="{{ $link(today()) }}">Go to today to add</a>
            @endif
        </div>
        <div class="pday-jobs">
            @foreach($jobs as $slug => [$english, $luganda, , $unit])
                @php
                    $entries = $dayEntries->where('job', $slug);
                    $total = $slug === 'problem' ? $entries->count() : $entries->sum(fn ($entry) => $entry['amount'] ?? 0);
                    // Records belong to the day they are made, so only today's cards open a form.
                    // Without a house a card points to the notice that says what to do.
                    $url = $selectedHouse ? route('daily.'.$slug, ['batch' => $selectedHouse->animal_group_id, 'house' => $selectedHouse->id]) : '#house-required';
                    // Feed and water are one figure for the whole day: saving again replaces it, so it is changed, not added to.
                    $action = in_array($slug, ['feed', 'water'], true) && $total > 0 ? 'Change total' : '+ Add';
                @endphp
                @if($isToday)<a class="pday-card" href="{{ $url }}">@else<div class="pday-card">@endif
                    @include('poultry.daily._job_picture', ['job' => $slug])
                    <span class="pday-card__text">
                        <strong>{{ $english }} <span lang="lg">/&nbsp;{{ $luganda }}</span></strong>
                    </span>
                    @if($slug === 'litter')
                        {{-- Old litter out and new litter in are different things, so they are never added together. --}}
                        @foreach(['litter' => 'removed', 'litter_laid' => 'laid'] as $type => $word)
                            @if($bags = $entries->where('type', $type)->sum(fn ($entry) => $entry['amount'] ?? 0))<span class="pday-card__total">{{ $number($bags) }} {{ $bags == 1 ? 'bag' : 'bags' }} {{ $word }}</span>@endif
                        @endforeach
                    @elseif($total > 0)<span class="pday-card__total">{{ $number($total) }} {{ $unit === 'birds' && $total == 1 ? 'bird' : ($total == 1 ? (['eggs' => 'egg', 'bags' => 'bag'][$unit] ?? $unit) : $unit) }}</span>@endif
                    @if($slug === 'deaths' && ! $total && $entries->whereNotNull('amount')->isNotEmpty())<span class="pday-card__total">None died</span>@php($total = null)@endif
                    @if($isToday)<span class="pday-card__add">{{ $action }}</span>@elseif($total === 0 || $total === 0.0)<span class="pday-card__empty">Nothing</span>@endif
                @if($isToday)</a>@else</div>@endif
            @endforeach
        </div>
    </section>

    @if($isToday && $myTasks->isNotEmpty())
        <section class="pday-panel">
            <h3>My assigned tasks</h3>
            <div class="pday-list">
                @foreach($myTasks as $task)
                    <a class="pday-task" href="{{ route('my-tasks.record', $task->id) }}">
                        <strong>{{ $task->task_name }}</strong>
                        @if($myTaskToday->contains($task->id))<small>Recorded today</small>@endif
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <section class="pday-panel" id="today-entries">
        <h3>Saved on this day</h3>
        @if($dayEntries->isEmpty())
            <p class="pday-none">{{ $isToday ? 'Nothing saved yet' : 'Nothing was saved' }}</p>
        @else
            <ul class="pday-list">
                @foreach($dayEntries as $entry)
                    <li><span>{{ $entry['label'] }}<time>{{ $clock($entry['time']) }}</time></span><strong>{{ $entry['quantity'] }}</strong></li>
                @endforeach
            </ul>
        @endif
    </section>

    @if($selectedHouse)
        <details class="pday-panel pday-week">
            <summary>{{ $selectedHouse->house_number }}, {{ $isToday ? 'last 7 days' : '7 days to '.$day->format('j F') }}</summary>
            <table>
                <thead><tr><th>Day</th><th>Eggs</th><th>Feed (kg)</th><th>Water (L)</th><th>Deaths</th></tr></thead>
                <tbody>
                    @foreach($week as $row)
                        <tr @class(['is-shown' => $loop->first])>
                            <td><a href="{{ $link($row['day']) }}">{{ $row['day']->isToday() ? 'Today' : $row['day']->format('D j M') }}</a></td>
                            <td>{{ $shown($row['eggs']) }}</td>
                            <td>{{ $shown($row['feed']) }}</td>
                            <td>{{ $shown($row['water']) }}</td>
                            <td @class(['is-bad' => $row['deaths'] > 0])>{{ $shown($row['deaths']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </details>
    @endif
</div>
@endsection
