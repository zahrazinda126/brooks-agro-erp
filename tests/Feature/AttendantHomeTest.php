<?php

namespace Tests\Feature;

use App\Models\{AnimalGroup, Department, Employee, PoultryHouse, PoultryHouseAssignment, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The poultry attendant's home: their houses, the six jobs, and everything they recorded today. */
class AttendantHomeTest extends TestCase
{
    use RefreshDatabase;

    private const JOBS = ['eggs' => 'Amagi', 'deaths' => 'Ezifudde', 'feed' => 'Emmere', 'water' => 'Amazzi', 'sick' => 'Enkoko endwadde', 'problem' => 'Ekizibu'];

    private function attendant(): User
    {
        $this->seed();
        $poultry = Department::where('code', 'poultry')->value('id');
        $employee = Employee::create(['staff_no' => 'T-1', 'first_name' => 'Test', 'last_name' => 'Attendant', 'status' => 'active', 'department_id' => $poultry]);

        return User::create(['username' => 'attendant-t', 'name' => 'Test Attendant', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'poultry-attendant')->value('id'),
            'department_id' => $poultry, 'employee_id' => $employee->id, 'is_active' => true, 'must_change_password' => false]);
    }

    public function test_jobs_are_shown_but_cannot_be_opened_without_a_house(): void
    {
        $page = $this->actingAs($this->attendant())->get(route('daily.index'))->assertOk()->assertSee('No house assigned yet');
        foreach (self::JOBS as $luganda) {
            $page->assertSee($luganda);
        }
        $page->assertDontSee('/eggs?house=', false);
    }

    public function test_each_house_has_its_own_jobs_and_entries_including_water_sick_birds_and_problems(): void
    {
        $user = $this->attendant();
        $batch = AnimalGroup::create(['code' => 'T-001', 'department_id' => $user->department_id, 'purpose' => 'layer', 'received_date' => today(), 'quantity_received' => 200, 'current_quantity' => 200, 'status' => 'active']);
        [$first, $second] = collect(['Test House 81', 'Test House 82'])->map(function ($name) use ($batch, $user) {
            $house = PoultryHouse::create(['house_number' => $name, 'house_type' => 'standard', 'animal_group_id' => $batch->id, 'bird_quantity' => 100, 'is_active' => true]);
            PoultryHouseAssignment::create(['poultry_house_id' => $house->id, 'employee_id' => $user->employee_id, 'assigned_from' => today(), 'assigned_by' => $user->id]);

            return $house;
        })->all();

        $home = $this->actingAs($user)->get(route('daily.index', ['house' => $second->id]))->assertOk()->assertSee('Nothing saved yet');
        foreach (self::JOBS as $job => $luganda) {
            $home->assertSee($luganda)->assertSee(route("daily.$job", ['batch' => $batch->id, 'house' => $second->id]));
        }

        $this->post(route('daily.water.store', $batch), ['poultry_house_id' => $first->id, 'quantity' => 240])->assertSessionHasNoErrors();
        $this->post(route('daily.sick.store', $batch), ['poultry_house_id' => $first->id, 'quantity' => 3, 'details' => 'weak'])->assertSessionHasNoErrors();
        $this->post(route('daily.problem.store', $batch), ['poultry_house_id' => $first->id, 'category' => 'drinkers', 'details' => 'leaking'])->assertSessionHasNoErrors();

        $this->get(route('daily.index', ['house' => $first->id]))->assertOk()
            ->assertSee('The manager has been told.')->assertSee('last 7 days')->assertSeeInOrder(['Today', '240', today()->subDay()->format('D j M')])->assertSee('240 litres')->assertSee('3 birds')->assertSee('Drinkers or water');
        $this->get(route('daily.index', ['house' => $second->id]))->assertOk()->assertSee('Nothing saved yet');
    }

    /** @return array{User, AnimalGroup, PoultryHouse} */
    private function attendantWithHouse(): array
    {
        $user = $this->attendant();
        $batch = AnimalGroup::create(['code' => 'T-001', 'department_id' => $user->department_id, 'purpose' => 'layer', 'received_date' => today(), 'quantity_received' => 100, 'current_quantity' => 100, 'status' => 'active']);
        $house = PoultryHouse::create(['house_number' => 'Test House 81', 'house_type' => 'standard', 'animal_group_id' => $batch->id, 'bird_quantity' => 100, 'is_active' => true]);
        PoultryHouseAssignment::create(['poultry_house_id' => $house->id, 'employee_id' => $user->employee_id, 'assigned_from' => today(), 'assigned_by' => $user->id]);

        return [$user, $batch, $house];
    }

    public function test_water_saved_again_replaces_the_days_total(): void
    {
        [$user, $batch, $house] = $this->attendantWithHouse();
        $save = fn ($litres) => $this->actingAs($user)->post(route('daily.water.store', $batch), ['poultry_house_id' => $house->id, 'quantity' => $litres]);
        $reports = fn () => DB::table('poultry_house_reports')->where('report_type', 'water')->orderBy('id');
        $litres = fn ($expected) => $this->get(route('daily.index'))->assertOk()->assertViewHas('week', fn ($week) => $week->first()['water'] === $expected);

        $save(240)->assertSessionHasNoErrors();
        $this->get(route('daily.water', ['batch' => $batch, 'house' => $house->id]))->assertOk()->assertSee('You already saved 240 litres today');
        $save(300)->assertSessionHasNoErrors();
        $litres(300.0)->assertSee('Change total');
        $this->assertSame(1, $reports()->count());

        // Approved water stays: a higher total adds the rest, a lower one is refused.
        $reports()->update(['verification_status' => 'approved']);
        $save(350)->assertSessionHasNoErrors();
        $this->assertEquals([300, 50], $reports()->pluck('quantity')->all());
        $save(200)->assertSessionHasErrors('quantity');
        $litres(350.0);

        // Water the supervisor sent back no longer counts, so entering it again is not counted twice.
        $reports()->where('quantity', 50)->update(['verification_status' => 'returned']);
        $litres(300.0);
        $save(340)->assertSessionHasNoErrors();
        $litres(340.0);
    }

    public function test_no_deaths_is_kept_for_the_supervisor_until_a_death_is_recorded(): void
    {
        [$user, $batch, $house] = $this->attendantWithHouse();
        $save = fn ($died) => $this->actingAs($user)->post(route('daily.deaths.store', $batch), ['poultry_house_id' => $house->id, 'quantity_died' => $died])->assertSessionHasNoErrors();
        $none = fn () => DB::table('poultry_house_reports')->where('report_type', 'no_deaths');

        $this->actingAs($user)->get(route('daily.index'))->assertViewHas('week', fn ($week) => $week->first()['deaths'] === null);
        $save(0);
        $save(0);
        $this->assertSame(1, $none()->count());
        $this->assertDatabaseCount('mortality_records', 0);
        $this->assertSame(100, (int) $house->fresh()->bird_quantity);
        $this->get(route('daily.index'))->assertSee('None died')->assertViewHas('week', fn ($week) => $week->first()['deaths'] === 0.0);

        $manager = User::create(['username' => 'pm-t', 'name' => 'Test Manager', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'production-manager')->value('id'),
            'department_id' => Department::where('code', 'production')->value('id'), 'is_active' => true, 'must_change_password' => false]);
        $this->actingAs($manager)->get(route('supervision.index'))->assertOk()->assertSee('No deaths in Test House 81');
        $this->get(route('supervision.records.show', ['house_report', $none()->value('id')]))->assertOk()->assertSee('No deaths in Test House 81');

        $save(2);
        $this->assertSame(0, $none()->count());
        $save(0); // none since then: today's two deaths still stand
        $this->assertSame(0, $none()->count());
        $this->get(route('daily.index'))->assertDontSee('None died')->assertViewHas('week', fn ($week) => $week->first()['deaths'] === 2.0);
    }

    /** Sizes can be told apart without reading: growing eggs with this one coloured, and one to three dots. */
    public function test_each_egg_size_has_its_own_picture(): void
    {
        [$user, $batch, $house] = $this->attendantWithHouse();
        $html = $this->actingAs($user)->get(route('daily.eggs', ['batch' => $batch, 'house' => $house->id]))->assertOk()->getContent();

        foreach (['Small' => 1, 'Medium' => 2, 'Large' => 3] as $size => $position) {
            $this->assertSame(1, preg_match('/egg-card--'.$position.'">(.*?)<strong>'.$size.'<\/strong>/s', $html, $card), $size);
            $this->assertSame($position, substr_count($card[1], 'egg-size__dot'));
            preg_match_all('/class="(egg-size__egg[^"]*)"/', $card[1], $eggs);
            $this->assertSame([$position - 1], array_keys(preg_grep('/is-this/', $eggs[1])));
        }
    }

    public function test_the_egg_form_names_the_house(): void
    {
        [$user, $batch, $house] = $this->attendantWithHouse();
        $this->actingAs($user)->get(route('daily.eggs', ['batch' => $batch, 'house' => $house->id]))->assertOk()
            ->assertSee('Test House 81. Leave a measurement empty')->assertDontSee('House: T-001');
    }

    public function test_an_earlier_day_can_be_looked_at_but_not_added_to(): void
    {
        $user = $this->attendant();
        $batch = AnimalGroup::create(['code' => 'T-001', 'department_id' => $user->department_id, 'purpose' => 'layer', 'received_date' => today()->subWeek(), 'quantity_received' => 200, 'current_quantity' => 200, 'status' => 'active']);
        $house = PoultryHouse::create(['house_number' => 'Test House 81', 'house_type' => 'standard', 'animal_group_id' => $batch->id, 'bird_quantity' => 100, 'is_active' => true]);
        PoultryHouseAssignment::create(['poultry_house_id' => $house->id, 'employee_id' => $user->employee_id, 'assigned_from' => today()->subWeek(), 'assigned_by' => $user->id]);
        $at = now();
        $this->travelTo($at->copy()->subDays(2)->setTime(9, 0));
        $this->actingAs($user)->post(route('daily.water.store', $batch), ['poultry_house_id' => $house->id, 'quantity' => 240])->assertSessionHasNoErrors();
        $this->post(route('daily.feed-given.store', $batch), ['poultry_house_id' => $house->id, 'quantity_kg' => 12.5])->assertSessionHasNoErrors();
        $saved = today()->toDateString();
        $link = '/water?house='.$house->id;

        // Feed an attendant saves counts on its card and in the week.
        $this->get(route('daily.index'))->assertOk()->assertSee('Add to this day')->assertSee('+ Add')->assertSee($link, false)
            ->assertSee('12.5 kg')->assertSee('Change total')->assertViewHas('week', fn ($week) => $week->first()['feed'] === 12.5);

        $this->travelTo($at);
        $this->get(route('daily.index', ['day' => $saved]))->assertOk()->assertSee('240 litres')->assertSee('12.5 kg')->assertSee('Go to today to add')
            ->assertDontSee('+ Add')->assertDontSee($link, false)->assertViewHas('week', fn ($week) => $week->first()['water'] === 240.0);
        $this->get(route('daily.index'))->assertOk()->assertSee('Nothing saved yet');

        // A day still to come, or something that is not a date, shows today.
        foreach ([today()->addDay()->toDateString(), '2026-02-31', 'x'] as $wrong) {
            $this->get(route('daily.index', ['day' => $wrong]))->assertOk()->assertSee('Add to this day');
        }
        $this->get('/poultry/today?day[]=1')->assertOk()->assertSee('Add to this day');
    }
}
