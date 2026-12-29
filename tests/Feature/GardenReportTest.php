<?php

namespace Tests\Feature;

use App\Models\{Communication, DailyManagementReportSection, Department, FarmUnitRecord, GardenReport, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GardenReportTest extends TestCase
{
    use RefreshDatabase;

    private User $agronomist;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-18 10:00:00');
        $this->seed();
        $this->agronomist = $this->person('agronomist', 'garden');
        $this->manager = $this->person('production-manager', 'production');
    }

    private function person(string $role, string $department): User
    {
        return User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'),
            'department_id' => Department::where('code', $department)->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    private function write(string $type, string $date, string $action = 'send', array $more = [])
    {
        return $this->actingAs($this->agronomist)->post(route('garden-reports.save'), $more + ['type' => $type, 'date' => $date, 'action' => $action, 'summary' => "$type summary", 'activities' => 'Weeded']);
    }

    public function test_the_daily_report_goes_to_the_manager_and_into_the_production_report(): void
    {
        $this->write('daily', '2026-11-18')->assertSessionHasNoErrors()->assertRedirect();
        $report = GardenReport::sole();
        $this->assertSame('submitted', $report->status);
        $this->assertTrue(Communication::where('recipient_id', $this->manager->id)->where('subject', 'Garden report to check')->exists());

        $this->actingAs($this->manager)->get(route('garden-reports.index'))->assertOk()->assertSee('Waiting for your check');
        $this->post(route('garden-reports.review', $report), ['decision' => 'return'])->assertSessionHasErrors('review_note');
        $this->post(route('garden-reports.review', $report), ['decision' => 'return', 'review_note' => 'Name the plots'])->assertSessionHasNoErrors();
        $this->actingAs($this->agronomist)->get(route('garden-reports.write', ['type' => 'daily', 'date' => '2026-11-18']))->assertOk()->assertSee('Name the plots');

        // The manager opening the daily page makes the system's own draft; the accepted report replaces it.
        $this->actingAs($this->manager)->get(route('daily-reports.index'))->assertOk();
        $this->write('daily', '2026-11-18', 'send', ['summary' => 'Kituntu plots 1 and 2']);
        $this->actingAs($this->manager)->post(route('garden-reports.review', $report), ['decision' => 'accept'])->assertSessionHasNoErrors();
        $this->get(route('daily-reports.index'))->assertOk()->assertSee('Kituntu plots 1 and 2');
        $section = DailyManagementReportSection::where('section_code', 'garden')->sole();
        $this->assertSame(['Kituntu plots 1 and 2', 'draft'], [$section->summary, $section->status]);

        // Accepted reports are locked.
        $this->write('daily', '2026-11-18', 'send', ['summary' => 'Changed later']);
        $this->actingAs($this->manager)->post(route('garden-reports.review', $report), ['decision' => 'return', 'review_note' => 'Too late']);
        $this->assertSame(['Kituntu plots 1 and 2', 'accepted', null], array_values($report->fresh()->only(['summary', 'status', 'review_note'])));
    }

    public function test_the_managers_own_section_is_never_overwritten(): void
    {
        $this->actingAs($this->manager)->post(route('daily-reports.save'), ['report_date' => '2026-11-18', 'department_code' => 'production', 'unit_code' => 'garden', 'summary' => 'Mine', 'action' => 'share'])->assertSessionHasNoErrors();
        $this->write('daily', '2026-11-18');
        $this->actingAs($this->manager)->post(route('garden-reports.review', GardenReport::sole()), ['decision' => 'accept'])->assertSessionHasNoErrors();
        $this->assertSame(['Mine', 'manager_shared'], array_values(DailyManagementReportSection::where('section_code', 'garden')->sole()->only(['summary', 'status'])));
    }

    public function test_monthly_and_quarterly_reports_cover_their_whole_period(): void
    {
        $this->write('monthly', '2026-10-09')->assertSessionHasNoErrors();
        $this->write('quarterly', '2026-08-20')->assertSessionHasNoErrors();
        $dates = GardenReport::orderBy('period_type')->get()->map(fn ($r) => [$r->period_type, $r->period_start->toDateString(), $r->period_end->toDateString()])->all();
        $this->assertSame([['monthly', '2026-10-01', '2026-10-31'], ['quarterly', '2026-07-01', '2026-09-30']], $dates);

        // A month still running can be drafted, not sent; saving twice keeps one report.
        $this->write('monthly', '2026-11-10')->assertSessionHasErrors('date');
        $this->write('monthly', '2026-11-10', 'draft')->assertSessionHasNoErrors();
        $this->write('monthly', '2026-11-12', 'draft')->assertSessionHasNoErrors();
        $this->assertSame(1, GardenReport::whereDate('period_start', '2026-11-01')->count());
        $this->actingAs($this->manager)->get(route('garden-reports.show', GardenReport::where('status', 'draft')->sole()))->assertNotFound();
        DB::table('garden_reports')->where('period_type', 'monthly')->where('status', 'submitted')->update(['status' => 'accepted']);
        $this->assertSame(0, DailyManagementReportSection::count());
    }

    public function test_any_dates_show_their_reports_and_checked_figures(): void
    {
        foreach ([['2026-10-05', 40, 'approved'], ['2026-10-20', 25, 'approved'], ['2026-10-21', 7, 'submitted'], ['2026-11-02', 900, 'approved']] as [$day, $kg, $status]) {
            $record = FarmUnitRecord::create(['unit_code' => 'garden', 'record_type' => 'harvest', 'record_date' => $day, 'subject' => 'Okra', 'quantity' => $kg, 'measure_unit' => 'kg', 'status' => 'recorded', 'recorded_by' => $this->agronomist->id]);
            DB::table('farm_unit_records')->where('id', $record->id)->update(['verification_status' => $status]);
        }
        $this->write('monthly', '2026-10-09', 'send', ['summary' => 'October work']);
        $this->write('daily', '2026-11-17', 'send', ['summary' => 'November day']);

        $page = $this->actingAs($this->manager)->get(route('garden-reports.index', ['from' => '2026-10-03', 'to' => '2026-10-28']))->assertOk();
        $page->assertSee('Okra: 65 kg')->assertSee('1 more record is waiting')->assertSee('October work')->assertDontSee('November day');
        // Dates entered the wrong way round still work.
        $this->get(route('garden-reports.index', ['from' => '2026-11-18', 'to' => '2026-10-01']))->assertOk()->assertSee('Okra: 965 kg')->assertSee('November day');
        $this->get(route('garden-reports.index', ['from' => '2026-10-01', 'to' => '2026-11-18', 'type' => 'daily']))->assertDontSee('October work');
    }

    public function test_only_the_right_people_write_check_and_read(): void
    {
        $this->write('daily', '2026-11-18');
        $report = GardenReport::sole();
        $this->post(route('garden-reports.review', $report), ['decision' => 'accept'])->assertForbidden();
        $this->actingAs($this->manager)->get(route('garden-reports.write'))->assertForbidden();
        $this->get(route('operations.units.index', 'garden'))->assertOk();
        $this->get(route('dashboard'))->assertSee(route('garden-reports.index'));
        foreach (['casual-worker' => 'garden', 'sales-manager' => 'sales'] as $role => $department) {
            $this->actingAs($this->person($role, $department))->get(route('garden-reports.index'))->assertForbidden();
        }
        $this->actingAs($this->person('ceo', 'all'))->get(route('garden-reports.show', $report))->assertOk();
    }
}
