<?php

namespace Tests\Feature;

use App\Models\{Department, Employee, EmployeeRecord, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A worker leaves or is removed: items recorded, bed freed, records kept, and a way back. */
class WorkerLeavingTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;
    private int $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->hr = $this->login('hr-manager');
        $hostel = DB::table('staff_hostels')->insertGetId(['name' => 'Test hostel', 'is_active' => true]);
        $this->room = DB::table('staff_hostel_rooms')->insertGetId(['staff_hostel_id' => $hostel, 'room_number' => '4', 'bed_spaces' => 1, 'condition' => 'good', 'is_active' => true]);
    }

    private function login(string $role, ?Employee $employee = null, ?string $name = null): User
    {
        return User::create(['username' => $name ?? $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'employee_id' => $employee?->id, 'is_active' => true, 'must_change_password' => false]);
    }

    private function worker(string $name): Employee
    {
        return Employee::create(['staff_no' => 'BAF 7'.strlen($name).ord($name), 'first_name' => $name, 'last_name' => 'Test', 'status' => 'active', 'employment_type' => 'casual', 'hire_date' => '2026-01-10', 'base_salary' => 1, 'pay_frequency' => 'monthly', 'department_id' => Department::where('code', 'poultry')->value('id')]);
    }

    /** Gives the room, a bed and two pillows; returns the item ids. */
    private function give(Employee $worker): array
    {
        DB::table('staff_accommodation_allocations')->insert(['staff_hostel_room_id' => $this->room, 'employee_id' => $worker->id, 'checked_in_on' => '2026-02-01', 'recorded_by' => $this->hr->id]);

        return array_map(fn ($item) => DB::table('staff_accommodation_items')->insertGetId(['staff_hostel_room_id' => $this->room, 'employee_id' => $worker->id, 'item_name' => $item[0], 'quantity' => $item[1], 'is_returnable' => true, 'issued_on' => '2026-02-01', 'recorded_by' => $this->hr->id]), [['Bed', 1], ['Pillow', 2]]);
    }

    private function bedsTaken(): int
    {
        return DB::table('staff_accommodation_allocations')->whereNull('checked_out_on')->count();
    }

    public function test_removing_records_items_keeps_records_and_can_be_undone(): void
    {
        $worker = $this->worker('Amina');
        $account = $this->login('casual-worker', $worker, 'amina');
        [$bed, $pillow] = $this->give($worker);
        EmployeeRecord::create(['employee_id' => $worker->id, 'type' => 'leave', 'title' => 'Family visit', 'recorded_on' => today(), 'status' => 'pending', 'created_by' => $this->hr->id, 'recorded_by' => $this->hr->id]);
        $this->actingAs($this->hr);

        $this->get(route('employees.show', $worker))->assertOk()->assertSee(route('employees.leaving', ['employee' => $worker, 'remove' => 1]), false);
        $this->get(route('employees.leaving', ['employee' => $worker, 'remove' => 1]))->assertOk()->assertSee('Test hostel, Room 4')->assertSee('2 Pillow')->assertSee('Last day at work');
        $this->assertNotSoftDeleted($worker); // opening the page removes nobody
        $this->delete(route('employees.destroy', $worker), ['left_on' => today()->addDay()->toDateString()])->assertSessionHasErrors('left_on');
        $this->delete(route('employees.destroy', $worker), ['left_on' => '2026-01-01'])->assertSessionHasErrors('left_on');
        $this->assertNotSoftDeleted($worker);

        $this->delete(route('employees.destroy', $worker), ['left_on' => today()->subDay()->toDateString(), 'returned' => [$bed => 'Good', $pillow => '']])
            ->assertSessionHasNoErrors()->assertRedirect(route('employees.index'))->assertSessionHas('status', fn ($text) => str_contains($text, 'Not returned yet: 2 Pillow.'));
        $this->assertSoftDeleted($worker);
        $this->assertSoftDeleted($account);
        $this->assertSame(0, $this->bedsTaken());
        $this->assertSame('Good', DB::table('staff_accommodation_items')->where('id', $bed)->value('condition_on_return'));
        $this->assertNull(DB::table('staff_accommodation_items')->where('id', $pillow)->value('returned_on'));

        // Still findable, and every page that shows their history still opens.
        $this->get(route('employees.index')); // shows the "removed" message once
        $this->get(route('employees.index'))->assertDontSee('Amina Test')->assertSee('Left (1)');
        foreach (['terminated', 'all'] as $status) $this->get(route('employees.index', ['status' => $status]))->assertOk()->assertSee('Amina Test')->assertSee('Removed')->assertDontSee(route('employees.edit', $worker));
        $this->get(route('employees.show', $worker))->assertOk()->assertSee('Bring back')->assertSee('Record what was returned')->assertSee('Family visit')->assertDontSee('Remove worker')->assertDontSee('Edit staff details');
        $this->get(route('hr.records.index', 'leave'))->assertOk()->assertSee('Amina Test');
        $this->get(route('dashboard'))->assertOk();

        // The pillows come back later; the last day does not change.
        $this->get(route('employees.leaving', $worker))->assertOk()->assertSee('2 Pillow')->assertDontSee('Last day at work');
        $this->post(route('employees.leaving.store', $worker), ['returned' => [$pillow => 'Damaged']])->assertSessionHasNoErrors()->assertRedirect(route('employees.show', $worker));
        $this->assertSame('Damaged', DB::table('staff_accommodation_items')->where('id', $pillow)->value('condition_on_return'));
        $this->assertSame(today()->subDay()->toDateString(), Employee::withTrashed()->find($worker->id)->end_date->toDateString());

        $this->post(route('employees.restore', $worker))->assertRedirect(route('employees.show', $worker));
        $worker = Employee::findOrFail($worker->id);
        $this->assertSame('active', $worker->status);
        $this->assertNull($worker->end_date);
        $this->assertFalse((bool) User::findOrFail($account->id)->is_active);
        $this->get(route('employees.show', $worker))->assertOk()->assertSee('Enable login');
        $this->post(route('employees.restore', $worker))->assertRedirect()->assertSessionHasErrors();
    }

    public function test_marking_as_left_leads_to_the_items_and_direct_removal_frees_the_bed(): void
    {
        $this->actingAs($this->hr);
        $worker = $this->worker('Brian');
        [$bed] = $this->give($worker);
        $this->get(route('employees.leaving', $worker))->assertRedirect(route('employees.show', $worker)); // still working
        $this->post(route('employees.leaving.store', $worker))->assertRedirect()->assertSessionHasErrors();
        $this->assertSame(1, $this->bedsTaken());
        $form = ['first_name' => 'Brian', 'last_name' => 'Test', 'staff_no' => $worker->staff_no, 'phone' => '0700000301', 'base_salary' => 300000, 'employment_type' => 'casual', 'pay_frequency' => 'monthly', 'hire_date' => '2026-01-10', 'on_payroll' => 1, 'department_id' => $worker->department_id, 'status' => 'terminated'];
        $this->put(route('employees.update', $worker), $form)->assertSessionHasNoErrors()->assertRedirect(route('employees.leaving', $worker));
        $this->assertSame(today()->toDateString(), $worker->fresh()->end_date->toDateString());
        $this->get(route('employees.leaving', $worker))->assertOk()->assertSee('What did Brian return?');
        $this->post(route('employees.leaving.store', $worker), ['left_on' => today()->toDateString(), 'returned' => [$bed => 'Good']])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->bedsTaken());
        $this->assertNotSoftDeleted($worker);

        $plain = $this->worker('Carol');
        $this->put(route('employees.update', $plain), ['first_name' => 'Carol', 'staff_no' => $plain->staff_no] + $form)->assertSessionHasNoErrors()->assertRedirect(route('employees.show', $plain));
        $direct = $this->worker('Daudi');
        $this->give($direct);
        $this->delete(route('employees.destroy', $direct))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->bedsTaken());
    }

    public function test_nobody_can_remove_or_bring_back_someone_senior_or_without_the_right(): void
    {
        $boss = $this->worker('Eva');
        $account = $this->login('director', $boss, 'eva');
        $this->actingAs($this->hr);
        $this->get(route('employees.leaving', ['employee' => $boss, 'remove' => 1]))->assertForbidden();
        $this->delete(route('employees.destroy', $boss))->assertForbidden();
        $account->delete();
        $boss->delete();
        $this->post(route('employees.restore', $boss))->assertForbidden();
        $this->assertSoftDeleted($boss);

        $worker = $this->worker('Faith');
        $worker->delete();
        $this->actingAs($this->login('sales-manager'));
        foreach (['show', 'leaving'] as $page) $this->get(route("employees.$page", $worker))->assertForbidden();
        $this->post(route('employees.restore', $worker))->assertForbidden();
    }
}
