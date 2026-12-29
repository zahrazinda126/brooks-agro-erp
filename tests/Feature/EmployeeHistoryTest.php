<?php

namespace Tests\Feature;

use App\Models\{Department, Employee, EmployeeRecord, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** HR sees a person's records on their page, and can search every record list. */
class EmployeeHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private Employee $amina;

    private Employee $brian;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->hr = User::create(['username' => 'hr', 'name' => 'hr', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'hr-manager')->value('id'), 'department_id' => Department::where('code', 'hr')->value('id'), 'is_active' => true, 'must_change_password' => false]);
        $add = fn (string $name, string $no) => Employee::create(['staff_no' => $no, 'first_name' => $name, 'last_name' => 'Test', 'status' => 'active', 'employment_type' => 'permanent']);
        $this->amina = $add('Amina', 'BAF 951');
        $this->brian = $add('Brian', 'BAF 952');
        $record = fn (Employee $who, string $type, array $more) => EmployeeRecord::create($more + ['employee_id' => $who->id, 'type' => $type, 'recorded_on' => '2026-11-11', 'status' => 'recorded', 'created_by' => $this->hr->id]);
        $record($this->amina, 'leave', ['ends_on' => '2026-11-13', 'details' => 'Family visit']);
        $record($this->amina, 'training', ['title' => 'Bird handling', 'provider' => 'Vet school', 'details' => 'Passed']);
        $record($this->amina, 'employee-medical', ['details' => 'Private illness']);
        $record($this->amina, 'discipline', ['amount' => 20000, 'status' => 'pending', 'is_payroll_deduction' => true, 'details' => 'Broken gate']);
        $record($this->brian, 'leave', ['details' => 'Farm wedding']);
    }

    public function test_an_employee_page_shows_their_own_records_and_keeps_every_action(): void
    {
        $page = $this->actingAs($this->hr)->get(route('employees.show', $this->amina))->assertOk()
            ->assertSee('Family visit')->assertSee('Bird handling')->assertSee('Private illness')->assertDontSee('Farm wedding')
            ->assertSee(route('employees.edit', $this->amina))->assertSee('Issue a login')->assertSee(route('payroll.salary-accounts.show', $this->amina));
        foreach (['attendance', 'leave', 'overtime', 'contracts', 'advances', 'welfare', 'employee-medical', 'discipline', 'training'] as $module) {
            $page->assertSee(route('hr.records.create', ['module' => $module, 'employee' => $this->amina->id]));
        }
        $this->get(route('hr.records.create', ['module' => 'leave', 'employee' => $this->amina->id]))->assertOk()
            ->assertSeeInOrder(['value="'.$this->amina->id.'"', 'selected', 'BAF 951'], false);
    }

    public function test_records_the_viewer_may_not_open_stay_hidden_on_the_employee_page(): void
    {
        $role = Role::create(['code' => 'hr-clerk', 'name' => 'HR clerk', 'rank' => 20]);
        foreach (['hr', 'leave'] as $key) {
            DB::table('module_role')->insert(['module_id' => DB::table('modules')->where('key', $key)->value('id'), 'role_id' => $role->id, 'can_view' => true]);
        }
        $clerk = User::create(['username' => 'clerk', 'name' => 'clerk', 'password' => 'secret-pass', 'role_id' => $role->id, 'is_active' => true, 'must_change_password' => false]);
        $this->actingAs($clerk)->get(route('employees.show', $this->amina))->assertOk()
            ->assertSee('Family visit')->assertDontSee('Private illness')->assertDontSee('Broken gate')->assertDontSee('+ Add record');
    }

    public function test_record_lists_can_be_searched_and_show_what_was_saved(): void
    {
        $this->actingAs($this->hr);
        $this->get(route('hr.records.index', 'leave'))->assertOk()->assertSee('Farm wedding')->assertSee('11 Nov 2026 to 13 Nov 2026 (3 days)');
        foreach (['amina', 'BAF 951'] as $term) {
            $this->get(route('hr.records.index', ['module' => 'leave', 'q' => $term]))->assertSee('Family visit')->assertDontSee('Farm wedding');
        }
        $this->get(route('hr.records.index', ['module' => 'leave', 'q' => 'nobody']))->assertSee('Nobody matches this search.');
        $this->get(route('hr.records.index', 'training'))->assertSee('Bird handling')->assertSee('Vet school');
        $this->get(route('hr.records.index', 'discipline'))->assertSee('UGX 20,000')->assertSee('Pending');
    }
}
