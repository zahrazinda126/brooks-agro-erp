<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Department, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemAdminLookTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role, string $username, array $extra = []): User
    {
        return User::create($extra + ['username' => $username, 'name' => $username, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'department_id' => Department::value('id'), 'is_active' => true, 'must_change_password' => false, 'last_login_at' => now()]);
    }

    public function test_the_administrator_gets_their_own_dashboard_and_menu(): void
    {
        $this->seed();
        $admin = $this->person('system-admin', 'sysadmin');
        $this->person('finance-manager', 'sleepy', ['last_login_at' => null]);
        $this->post(route('login'), ['username' => 'sleepy', 'password' => 'wrong-pass']);
        $this->assertTrue(AuditLog::where('event', 'login_failed')->exists());

        $page = $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('class="admin-look"', false)->assertSee('All farm screens')
            ->assertSee('Accounts needing attention')->assertSee('sleepy')->assertSee('Never signed in')
            ->assertSee('Wrong password');
        // Nothing is lost from the menu: the farm screens are still linked.
        $page->assertSee('href="'.route('reports.centre').'"', false)->assertSee('id="navGroups"', false)
            ->assertDontSee('href="'.route('supervision.index').'"', false)->assertDontSee('href="'.route('poultry-houses.index').'"', false);
        $this->get(route('inventory.index'))->assertOk();
    }

    public function test_the_administrator_can_reach_employees_and_issue_a_login(): void
    {
        $this->seed();
        $admin = $this->person('system-admin', 'sysadmin');
        $employee = \App\Models\Employee::create(['staff_no' => 'BAF 950', 'first_name' => 'Test', 'last_name' => 'Person', 'status' => 'active']);
        $link = 'href="'.route('employees.index').'"';
        $this->actingAs($admin)->get(route('dashboard'))->assertSee($link, false);
        $this->get(route('executive.index', ['screen' => 'security']))->assertSee('Staff without an account (1)')->assertSee(route('employees.account.create', $employee), false);
        $this->get(route('employees.index'))->assertOk()->assertSee('BAF 950');
        $this->get(route('employees.show', $employee))->assertOk()->assertSee('Issue a login');
        $this->post(route('employees.account.store', $employee), ['email' => 'test.person@example.com', 'role_id' => Role::where('code', 'hr-manager')->value('id')])->assertSessionHasNoErrors()->assertRedirect(route('employees.show', $employee));
        $login = $employee->fresh()->user;
        $this->assertNotNull($login, User::pluck('username')->join(','));
        $this->assertTrue($login->canAccess('hr'));
    }

    public function test_other_roles_keep_their_look(): void
    {
        $this->seed();
        foreach (['ceo', 'finance-manager', 'hr-manager'] as $role) {
            $this->actingAs($this->person($role, 'p-'.$role))->get(route('dashboard'))->assertOk()
                ->assertDontSee('admin-look')->assertDontSee('All farm screens');
        }
    }

    public function test_the_administrator_sees_only_tabs_that_open(): void
    {
        $this->seed();
        $admin = $this->person('system-admin', 'sysadmin');
        foreach (['security', 'settings'] as $screen) {
            $this->actingAs($admin)->get(route('executive.index', ['screen' => $screen]))->assertOk()
                ->assertSee('System administration')->assertDontSee('Chief Executive Office')
                ->assertDontSee('href="'.route('executive.index', ['screen' => 'approvals']).'"', false);
        }
    }

    public function test_the_administrators_audit_trail_covers_everything_and_finance_keeps_its_own(): void
    {
        $this->seed();
        AuditLog::create(['auditable_type' => User::class, 'auditable_id' => 1, 'username' => 'x', 'event' => 'login_failed', 'description' => 'SYSTEM-WIDE-ENTRY', 'created_at' => now()]);
        $url = route('finance.admin.index', ['screen' => 'audit']);
        $this->actingAs($this->person('system-admin', 'sysadmin'))->get($url)->assertOk()->assertSee('SYSTEM-WIDE-ENTRY');
        $this->get($url.'?show=access')->assertOk()->assertSee('SYSTEM-WIDE-ENTRY');
        $this->get($url.'?show=work')->assertOk()->assertDontSee('SYSTEM-WIDE-ENTRY');
        $this->actingAs($this->person('finance-manager', 'fin'))->get($url)->assertOk()->assertDontSee('SYSTEM-WIDE-ENTRY');
    }
}
