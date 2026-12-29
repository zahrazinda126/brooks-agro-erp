<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Department, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = $this->person('system-admin', 'all');
    }

    private function person(string $role, string $department): User
    {
        return User::create(['username' => $role, 'name' => $role, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'department_id' => Department::where('code', $department)->value('id'), 'is_active' => true, 'must_change_password' => false]);
    }

    /** Every real request starts fresh; tests share one application, so forget what was read. */
    private function by(User $user): static
    {
        $this->app->forgetScopedInstances();

        return $this->actingAs($user->fresh());
    }

    private function flip(string $kind, string $code, bool $on)
    {
        return $this->by($this->admin)->put(route('system.switches.update', [$kind, $code]), ['on' => $on ? 1 : 0]);
    }

    public function test_a_switched_off_role_cannot_sign_in_and_open_sessions_end(): void
    {
        $sales = $this->person('sales-manager', 'sales');
        $this->by($sales)->get(route('dashboard'))->assertOk();
        $this->flip('role', 'sales-manager', false)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(AuditLog::where('event', 'system_switch')->where('user_id', $this->admin->id)->exists());

        $this->by($sales)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->app->forgetScopedInstances();
        $this->post(route('login.store'), ['username' => 'sales-manager', 'password' => 'secret-pass'])->assertSessionHasErrors('username');
        $this->assertGuest();

        $this->flip('role', 'sales-manager', true);
        $this->by($sales)->get(route('dashboard'))->assertOk();
    }

    public function test_a_switched_off_department_stops_its_staff_and_closes_its_pages(): void
    {
        $manager = $this->person('production-manager', 'production');
        $attendant = $this->person('poultry-attendant', 'poultry');
        $goats = $this->person('casual-worker', 'goats');
        $this->flip('department', 'poultry', false);

        $this->by($attendant)->get(route('daily.index'))->assertRedirect(route('login'));
        $this->by($manager)->get(route('batches.index'))->assertForbidden()->assertSee('switched off');
        $this->by($manager)->get(route('operations.units.index', ['unit' => 'goats']))->assertOk();
        $this->by($goats)->get(route('daily.index'))->assertOk(); // the shared daily work screen stays
    }

    public function test_a_switched_off_module_closes_for_everyone_even_the_administrator(): void
    {
        $sales = $this->person('sales-manager', 'sales');
        $this->by($sales)->get(route('sales.index'))->assertOk();
        $this->flip('module', 'sales', false);
        foreach ([$sales, $this->admin] as $user) $this->by($user)->get(route('sales.index'))->assertForbidden()->assertSee('Sales &amp; customers is switched off', false);
        $this->assertFalse($this->admin->fresh()->canAccess('sales'));
        $this->flip('module', 'sales', true);
        $this->by($sales)->get(route('sales.index'))->assertOk();
    }

    public function test_the_administrator_can_never_be_locked_out(): void
    {
        $this->flip('role', 'system-admin', false)->assertSessionHasErrors('action');
        $this->flip('department', 'all', false)->assertSessionHasErrors('action');
        $this->assertTrue(Role::where('code', 'system-admin')->first()->is_active);

        foreach ($this->app->make(\App\Services\SystemSwitches::class)->board() as $kind => $group) {
            foreach ($group['rows']->where('locked', false) as $row) $this->flip($kind, $row['code'], false)->assertSessionHasNoErrors();
        }
        foreach ([route('dashboard'), route('executive.index', ['screen' => 'security']), route('executive.index', ['screen' => 'settings']), route('finance.admin.index', ['screen' => 'audit'])] as $url) {
            $this->by($this->admin)->get($url)->assertOk();
        }
        $this->flip('module', 'finance', true)->assertRedirect();
        $this->by($this->admin)->get(route('finance.transactions.index'))->assertOk();
    }

    public function test_only_the_administrator_may_use_the_switches(): void
    {
        $this->by($this->person('ceo', 'all'))->put(route('system.switches.update', ['module', 'sales']), ['on' => 0])->assertForbidden();
        $this->flip('module', 'nonsense', false)->assertNotFound();
        $this->by($this->admin)->get(route('dashboard'))->assertSee('System switches');
    }

    public function test_editing_a_login_keeps_its_switched_off_role_selectable(): void
    {
        $sales = $this->person('sales-manager', 'sales');
        $employee = \App\Models\Employee::create(['staff_no' => 'BAF 950', 'first_name' => 'Test', 'last_name' => 'Person', 'status' => 'active', 'role_id' => $sales->role_id, 'department_id' => $sales->department_id]);
        $sales->update(['employee_id' => $employee->id]);
        $this->flip('role', 'sales-manager', false);
        $this->flip('department', 'sales', false);
        $page = $this->by($this->admin)->get(route('employees.account.edit', $employee))->assertOk();
        $page->assertSee('value="'.$sales->role_id.'"', false);
        $this->by($this->admin)->get(route('employees.edit', $employee))->assertOk()->assertSee('value="'.$sales->role_id.'"', false);
    }
}
