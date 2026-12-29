<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Department, Employee, EmployeeRecord, Role, User};
use App\Services\{AttendanceRecorder, CeoDailyReport, HrOverview};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceSheetTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    /** @var array<string, Employee> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['Amina', 'Brian', 'Carol', 'David', 'Esther'] as $i => $name) {
            $this->staff[$name] = Employee::create(['staff_no' => 'BAF 95'.$i, 'first_name' => $name, 'last_name' => 'Test', 'status' => 'active', 'employment_type' => 'permanent', 'hire_date' => '2026-01-01']);
        }
        $this->hr = User::create(['username' => 'hr', 'name' => 'hr', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'hr-manager')->value('id'), 'department_id' => Department::where('code', 'hr')->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    private function mark(array $marks, array $was = [], ?string $day = null)
    {
        $ids = fn (array $list) => collect($list)->mapWithKeys(fn ($mark, $name) => [$this->staff[$name]->id => $mark])->all();

        return $this->actingAs($this->hr)->post(route('hr.attendance.save'), ['date' => $day ?? today()->toDateString(), 'marks' => $ids($marks), 'was' => json_encode((object) $ids($was))]);
    }

    private function recordOf(string $name): ?EmployeeRecord
    {
        return EmployeeRecord::where('type', 'attendance')->where('employee_id', $this->staff[$name]->id)->get()->whenNotEmpty(fn ($all) => $this->assertCount(1, $all))->first();
    }

    public function test_the_sheet_marks_everyone_and_only_those_who_came_count_as_present(): void
    {
        $this->mark(['Amina' => 'present', 'Brian' => 'late', 'Carol' => 'absent', 'David' => 'off'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['present', 'late', 'absent', 'off', null], array_map(fn ($name) => $this->recordOf($name)?->category, array_keys($this->staff)));

        $hr = app(HrOverview::class)->build($this->hr->fresh());
        $card = collect($hr['cards'])->firstWhere('label', 'Present today');
        $this->assertSame(['2', '1 not recorded yet'], [$card['value'], $card['note']]);
        $this->assertSame(2, $hr['attendance']->last()['count']);
        $ceo = app(CeoDailyReport::class);
        $this->assertSame(2, (new \ReflectionMethod($ceo, 'staff'))->invoke($ceo, today()->toDateString())['present']);

        $this->get(route('hr.kpis.index'))->assertOk()->assertSee('2 of 5 active employees');
        $this->get(route('hr.reports.index', ['report' => 'attendance']))->assertOk()->assertSee('Absent')->assertSee('Day off');
        $this->get(route('hr.records.index', ['module' => 'attendance', 'view' => 'records']))->assertOk()->assertSee('4 attendance records')->assertSee('Late');
        $this->get(route('employees.show', $this->staff['Carol']))->assertSee('Last attendance: none yet');
        $this->assertSame(['BAF 950' => 'present', 'BAF 951' => 'late', 'BAF 952' => 'absent', 'BAF 953' => 'off'], AuditLog::where('module_key', 'attendance')->sole()->new_values);
    }

    public function test_the_automatic_mark_and_hr_notes_are_kept(): void
    {
        $worker = User::create(['username' => 'w', 'name' => 'w', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'casual-worker')->value('id'), 'employee_id' => $this->staff['Amina']->id, 'is_active' => true]);
        AttendanceRecorder::markPresent($worker, 'sign-in');
        $this->mark(['Amina' => 'present'], ['Amina' => 'present']);
        $this->assertSame('Automatically marked present from sign-in.', $this->recordOf('Amina')->details);

        // HR corrects it, and a later sign-in does not change it back.
        $this->mark(['Amina' => 'absent'], ['Amina' => 'present']);
        AttendanceRecorder::markPresent($worker, 'sign-in');
        $this->assertSame(['absent', 'Marked absent on the daily sheet.'], [$this->recordOf('Amina')->category, $this->recordOf('Amina')->details]);

        $this->post(route('hr.records.store', 'attendance'), ['employee_id' => $this->staff['Amina']->id, 'recorded_on' => today()->toDateString(), 'details' => 'Came at 9:30'])->assertSessionHasNoErrors();
        $this->mark(['Amina' => 'late'], ['Amina' => 'absent']);
        $this->assertSame(['late', 'Came at 9:30'], [$this->recordOf('Amina')->category, $this->recordOf('Amina')->details]);
        $this->get(route('hr.records.index', 'attendance'))->assertSee('Came at 9:30');
    }

    public function test_an_old_page_does_not_undo_a_mark_saved_by_someone_else(): void
    {
        $this->mark(['Amina' => 'absent']);
        $this->mark(['Amina' => 'late'], ['Amina' => 'absent']);
        $this->mark(['Amina' => 'absent', 'Brian' => 'present'], ['Amina' => 'absent']);
        $this->assertSame(['late', 'present'], [$this->recordOf('Amina')->category, $this->recordOf('Brian')->category]);
    }

    public function test_the_sheet_lists_the_right_people_and_suggests_leave(): void
    {
        $this->staff['Brian']->update(['status' => 'terminated']);
        $this->staff['Carol']->update(['hire_date' => today()]);
        EmployeeRecord::create(['employee_id' => $this->staff['David']->id, 'type' => 'leave', 'recorded_on' => today()->subDays(3), 'ends_on' => today()->addDay(), 'status' => 'recorded']);
        $id = $this->staff['David']->id;
        $this->actingAs($this->hr)->get(route('hr.records.index', 'attendance'))->assertOk()
            ->assertSee('Amina Test')->assertDontSee('Brian Test')->assertSee('Carol Test')->assertSee('On leave until')
            ->assertSee('name="marks['.$id.']" value="leave" checked', false)->assertSee(route('hr.records.index', ['module' => 'attendance', 'view' => 'records']));
        $this->assertNull($this->recordOf('David'));
        $this->get(route('hr.records.index', ['module' => 'attendance', 'date' => today()->subDay()->toDateString()]))->assertOk()->assertDontSee('Carol Test');
    }

    public function test_wrong_days_marks_and_people_are_refused(): void
    {
        $this->mark(['Amina' => 'present'], [], today()->addDay()->toDateString())->assertSessionHasErrors('date');
        $this->mark(['Amina' => 'sleeping'])->assertSessionHasErrors();
        $this->assertNull($this->recordOf('Amina'));

        $role = Role::create(['code' => 'viewer', 'name' => 'Viewer', 'rank' => 20]);
        DB::table('module_role')->insert(['module_id' => DB::table('modules')->where('key', 'attendance')->value('id'), 'role_id' => $role->id, 'can_view' => true]);
        $this->hr = User::create(['username' => 'v', 'name' => 'v', 'password' => 'secret-pass', 'role_id' => $role->id, 'is_active' => true, 'must_change_password' => false]);
        $this->mark(['Amina' => 'present'])->assertForbidden();
        $this->get(route('hr.records.index', 'attendance'))->assertOk()->assertSee('Not marked')->assertDontSee('Save attendance');
    }
}
