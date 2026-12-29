<?php

namespace Tests\Feature;

use App\Models\{Department, Employee, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffRegisterTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_register_keeps_every_filter_and_action(): void
    {
        $this->seed();
        $goats = Department::where('code', 'goats')->value('id');
        $add = fn (string $name, string $status, array $more = []) => Employee::create($more + ['staff_no' => 'BAF '.$name, 'first_name' => $name, 'last_name' => 'Test', 'status' => $status, 'employment_type' => 'casual', 'hire_date' => '2026-01-10']);
        $amina = $add('Amina', 'active', ['department_id' => $goats, 'phone' => '0700111222']);
        $add('Brian', 'active', ['hire_date' => '2026-06-10']);
        $add('Carol', 'suspended');
        $add('David', 'terminated');
        $hr = User::create(['username' => 'hr', 'name' => 'hr', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'hr-manager')->value('id'), 'department_id' => Department::where('code', 'hr')->value('id'), 'is_active' => true, 'must_change_password' => false]);
        $see = function (array $query, array $shown) use ($hr) {
            $page = $this->actingAs($hr)->get(route('employees.index', $query))->assertOk();
            foreach (['Amina', 'Brian', 'Carol', 'David'] as $name) in_array($name, $shown, true) ? $page->assertSee("$name Test") : $page->assertDontSee("$name Test");

            return $page;
        };

        $see([], ['Amina', 'Brian'])->assertSee('Active (2)')->assertSee('Suspended (1)')->assertSee('Left (1)')
            ->assertSee(route('employees.create'))->assertSee(route('hr.accommodation.index'))->assertSee(route('employees.show', $amina))->assertSee(route('employees.edit', $amina));
        // The menu already has accommodation for HR, so the page does not repeat it; the Director has no such menu item.
        $see([], ['Amina', 'Brian'])->assertDontSee('Staff accommodation</a>', false);
        $director = User::create(['username' => 'director', 'name' => 'director', 'password' => 'secret-pass', 'role_id' => Role::where('code', 'director')->value('id'), 'is_active' => true, 'must_change_password' => false]);
        $this->actingAs($director)->get(route('employees.index'))->assertOk()->assertSee('Staff accommodation</a>', false);
        $see(['status' => 'suspended'], ['Carol']);
        $see(['status' => 'terminated'], ['David']);
        $see(['status' => 'all'], ['Amina', 'Brian', 'Carol', 'David']);
        $see(['department' => $goats], ['Amina']);
        $see(['q' => '0700111222'], ['Amina'])->assertSee('1 person found');
        $see(['from' => '2026-06-01', 'to' => '2026-06-30'], ['Brian']);
    }
}
