<?php

namespace Tests\Feature;

use App\Models\{Department, Employee, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Registering a worker leads straight to their room and what they were given. */
class WorkerIssueTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role): User
    {
        return User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    public function test_registering_leads_to_the_room_and_items_page(): void
    {
        $this->seed();
        $hr = $this->person('hr-manager');
        $hostel = DB::table('staff_hostels')->insertGetId(['name' => 'Test hostel', 'is_active' => true]);
        $room = DB::table('staff_hostel_rooms')->insertGetId(['staff_hostel_id' => $hostel, 'room_number' => '4', 'bed_spaces' => 1, 'condition' => 'good', 'is_active' => true]);
        DB::table('staff_accommodation_items')->insert(['staff_hostel_room_id' => $room, 'item_name' => 'Wardrobe', 'quantity' => 1, 'is_returnable' => true, 'issued_on' => today(), 'recorded_by' => $hr->id]);

        $response = $this->actingAs($hr)->post(route('employees.store'), ['first_name' => 'Amina', 'last_name' => 'Test', 'phone' => '0700000301', 'base_salary' => 300000, 'employment_type' => 'permanent', 'pay_frequency' => 'monthly', 'hire_date' => today()->toDateString(),
            'status' => 'active', 'on_payroll' => 1, 'department_id' => Department::where('code', 'poultry')->value('id')])->assertSessionHasNoErrors();
        $worker = Employee::where('first_name', 'Amina')->firstOrFail();
        $response->assertRedirect(route('employees.issue', ['employee' => $worker, 'new' => 1]));
        $this->get(route('employees.issue', ['employee' => $worker, 'new' => 1]))->assertOk()->assertSee('What was Amina given?')->assertSee('Mattress')->assertSee('Test hostel, Room 4')->assertSee('1 Wardrobe')->assertSee('Skip for now');

        $save = fn (Employee $to, array $data) => $this->actingAs($hr)->post(route('employees.issue.store', $to), $data + ['given_on' => today()->toDateString()]);
        $save($worker, [])->assertSessionHasErrors('given');
        $save($worker, ['other' => [['name' => 'Torch', 'quantity' => '']]])->assertSessionHasErrors('other.0.quantity');
        $save($worker, ['staff_hostel_room_id' => $room, 'given' => [0 => 1, 2 => 2, 4 => ''], 'other' => [['name' => 'Torch', 'quantity' => 1], ['name' => '', 'quantity' => '']]])
            ->assertSessionHasNoErrors()->assertRedirect(route('employees.show', $worker));
        $this->assertSame(['Bed' => 1.0, 'Pillow' => 2.0, 'Torch' => 1.0], DB::table('staff_accommodation_items')->where('employee_id', $worker->id)->where('staff_hostel_room_id', $room)->pluck('quantity', 'item_name')->map(fn ($q) => (float) $q)->all());
        $this->get(route('employees.show', $worker))->assertSee('Test hostel, Room 4')->assertSee('1 Bed, 2 Pillow, 1 Torch');

        // One room per person, and never more people than beds.
        $save($worker, ['staff_hostel_room_id' => $room])->assertSessionHasErrors('staff_hostel_room_id');
        $other = Employee::create(['staff_no' => 'T-9', 'first_name' => 'Brian', 'last_name' => 'Test', 'status' => 'active']);
        $save($other, ['staff_hostel_room_id' => $room])->assertSessionHasErrors('staff_hostel_room_id');
        $this->get(route('employees.issue', $other))->assertOk()->assertSee('Every room is full.');
        $save($other, ['given' => [1 => 1]])->assertSessionHasNoErrors(); // items without a room
        $this->assertSame(1, DB::table('staff_accommodation_allocations')->count());
        $this->actingAs($this->person('sales-manager'))->get(route('employees.issue', $other))->assertForbidden();
    }
}
