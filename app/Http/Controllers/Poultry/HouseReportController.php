<?php

namespace App\Http\Controllers\Poultry;

use App\Models\AnimalGroup;
use App\Models\AuditLog;
use App\Models\PoultryHouse;
use App\Services\CommunicationService;
use App\Support\MixedFeedStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Worker reports for their house, added after the Brooks Farm Hub survey (25 Oct 2026):
 * water given, sick birds seen, and problems. Each goes to the supervisor's Daily Collection
 * Approvals like eggs, deaths and feed; sick birds and problems also tell the Production Manager.
 * Same house rules as the other worker screens (DailyEntryController).
 */
class HouseReportController extends DailyEntryController
{
    public const TYPES = [
        'water' => ['English' => 'Water', 'Luganda' => 'Amazzi', 'route' => 'daily.water'],
        'sick_birds' => ['English' => 'Sick birds', 'Luganda' => 'Enkoko endwadde', 'route' => 'daily.sick'],
        'litter' => ['English' => 'Litter', 'Luganda' => 'Kasasiro', 'route' => 'daily.litter'],
        'problem' => ['English' => 'Problem', 'Luganda' => 'Ekizibu', 'route' => 'daily.problem'],
    ];

    public const PROBLEMS = [
        'drinkers' => 'Drinkers or water',
        'feeders' => 'Feeders or feed',
        'building' => 'House: roof, walls, doors, mesh',
        'electricity' => 'Electricity or lights',
        'predators' => 'Predators, rats or pests',
        'other' => 'Something else',
    ];

    public static function mayReport($user): bool
    {
        return collect(['egg-entry', 'mortality-entry', 'feed-consumption'])->contains(fn ($key) => $user->canAccess($key));
    }

    public function form(Request $request, AnimalGroup $batch): View
    {
        $type = $request->route('type');
        abort_unless(isset(self::TYPES[$type]) && self::mayReport($request->user()), 403);
        $this->assertVisible($request, $batch);
        $houses = $this->feedHousesFor($request, $batch);
        abort_if($houses->isEmpty(), 422, 'No poultry house is assigned to this batch.');

        $selectedHouse = $houses->firstWhere('id', (int) $request->query('house')) ?? $houses->first();
        $water = $type === 'water' ? $this->waterToday($selectedHouse)->orderBy('id')->get() : collect();

        return view('poultry.daily.report', [
            // The day's figure so far, so the form opens on it and the worker corrects the total.
            'waterToday' => (float) $water->sum('quantity'),
            'waterNote' => $water->where('verification_status', 'submitted')->last()?->details,
            'type' => $type,
            // Litter opens on two buttons; each leads to its own form.
            'work' => $type === 'litter' && in_array($request->query('work'), ['removed', 'laid'], true) ? $request->query('work') : null,
            'meta' => self::TYPES[$type],
            'problems' => self::PROBLEMS,
            'batch' => $batch,
            'houseChoices' => $this->houseChoicesFor($request, $batch),
            'selectedHouse' => $selectedHouse,
        ]);
    }

    /** Water reported for a house today, leaving out what the supervisor sent back. */
    private function waterToday(PoultryHouse $house)
    {
        return DB::table('poultry_house_reports')->where('poultry_house_id', $house->id)->where('report_type', 'water')
            ->whereDate('reported_on', today())->where('verification_status', '!=', 'returned');
    }

    public function store(Request $request, AnimalGroup $batch): RedirectResponse
    {
        $type = $request->route('type');
        abort_unless(isset(self::TYPES[$type]) && self::mayReport($request->user()), 403);
        $this->assertVisible($request, $batch);

        $data = $request->validate([
            'poultry_house_id' => ['required', 'exists:poultry_houses,id'],
            'quantity' => [$type === 'problem' ? 'nullable' : 'required', 'numeric', $type === 'water' ? 'min:0' : 'min:1', 'max:1000000', ...($type === 'litter' ? ['integer'] : [])],
            'litter_work' => [$type === 'litter' ? 'required' : 'exclude', Rule::in(['removed', 'laid'])],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'category' => [$type === 'problem' ? 'required' : 'nullable', Rule::in(array_keys(self::PROBLEMS))],
            'details' => [in_array($type, ['water', 'litter'], true) ? 'nullable' : 'required', 'string', 'max:1000'],
        ], [
            'quantity.required' => ['water' => 'Enter how many litres of water you gave.', 'litter' => 'Enter how many bags.'][$type] ?? 'Enter how many birds look sick.',
            'quantity.min' => $type === 'litter' ? 'Enter how many bags.' : 'Enter a number that is at least :min.',
            'litter_work.required' => 'Go back and choose old litter or new litter.',
            'category.required' => 'Choose what the problem is about.',
            'details.required' => $type === 'problem' ? 'Say what is wrong.' : 'Say what you saw.',
        ]);
        $house = $this->feedHousesFor($request, $batch)->firstWhere('id', (int) $data['poultry_house_id']);
        abort_unless($house, 403, 'This poultry house is not assigned to you or does not contain this batch.');
        if ($type === 'sick_birds' && (float) $data['quantity'] > $house->bird_quantity) {
            return back()->withInput()->withErrors(['quantity' => 'There are only '.number_format($house->bird_quantity).' birds in '.$house->house_number.'.']);
        }

        // One Litter card for the attendant, two kinds of record behind it.
        $laid = ($data['litter_work'] ?? null) === 'laid';
        DB::transaction(function () use ($request, $batch, $house, $type, $data, $laid) {
            $quantity = $data['quantity'] ?? null;
            $before = null;
            if ($type === 'water') {
                // The figure is the day's total, like feed: saving again replaces it. What a supervisor
                // already approved stays, and only the extra goes to be checked.
                PoultryHouse::whereKey($house->id)->lockForUpdate()->first();
                $before = ['quantity' => (float) $this->waterToday($house)->sum('quantity')];
                $approved = (float) $this->waterToday($house)->where('verification_status', 'approved')->sum('quantity');
                $quantity = round((float) $quantity - $approved, 2);
                if ($quantity < 0) {
                    throw ValidationException::withMessages(['quantity' => MixedFeedStock::kg($approved).' litres are already approved for this house today, so the total cannot be lower. Ask your supervisor if that figure is wrong.']);
                }
                $this->waterToday($house)->where('verification_status', 'submitted')->delete();
                if ($quantity == 0 && $approved > 0) return;
            }
            $id = DB::table('poultry_house_reports')->insertGetId([
                'animal_group_id' => $batch->id, 'poultry_house_id' => $house->id, 'unit_code' => 'poultry',
                'report_type' => $laid ? 'litter_laid' : $type, 'reported_on' => today(), 'quantity' => $quantity,
                'weight_kg' => $type === 'litter' && ! $laid ? ($data['weight_kg'] ?? null) : null,
                'category' => $data['category'] ?? null, 'details' => $data['details'] ?? null,
                'recorded_by' => $request->user()->id, 'verification_status' => 'submitted',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            AuditLog::record('poultry_house_report', null, ($laid ? 'New litter laid' : self::TYPES[$type]['English']).' reported for '.$house->house_number.'.', $before, ['id' => $id] + $data, 'poultry');
        });

        if (in_array($type, ['sick_birds', 'problem'], true)) {
            $what = $type === 'sick_birds' ? (int) $data['quantity'].' sick bird(s)' : 'a problem ('.self::PROBLEMS[$data['category']].')';
            app(CommunicationService::class)->toRole('production-manager',
                ucfirst($what).' in '.$house->house_number,
                $request->user()->displayName().' reported '.$what.' in '.$house->house_number.': '.$data['details'],
                $request->user()->id, route('supervision.index', absolute: false));
        }

        return redirect()->route('daily.index', ['house' => $house->id])->with('done', [
            'what' => $type === 'litter' ? number_format((float) $data['quantity']).((int) $data['quantity'] === 1 ? ' bag' : ' bags').($laid ? ' of new litter laid' : ' of old litter removed') : ($type === 'water' ? number_format((float) $data['quantity']).' litres of water' : ($type === 'sick_birds' ? (int) $data['quantity'].' sick '.((int) $data['quantity'] === 1 ? 'bird' : 'birds') : 'Problem reported')),
            'where' => $house->house_number,
            'note' => ['water' => null, 'litter' => 'The supervisor will check it.'][$type] ?? ($type === 'water' ? null : 'The manager has been told.'),
        ]);
    }
}
