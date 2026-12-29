<?php

namespace Tests\Feature;

use App\Models\{Employee, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountsListTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private string $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = $this->login('system-admin', 'boss');
        $this->list = route('executive.index', ['screen' => 'security']);
    }

    private function login(string $role, string $name, ?string $staffStatus = null, bool $active = true): User
    {
        $employee = $staffStatus ? Employee::create(['staff_no' => 'BAF '.$name, 'first_name' => $name, 'last_name' => 'Test', 'status' => $staffStatus]) : null;

        return User::create(['username' => $name, 'name' => $name, 'password' => 'secret-pass', 'role_id' => Role::where('code', $role)->value('id'), 'employee_id' => $employee?->id, 'is_active' => $active, 'must_change_password' => false]);
    }

    public function test_the_list_shows_status_searches_and_pages(): void
    {
        $this->login('cashier', 'gone', 'terminated', false);
        $this->login('cashier', 'paused', 'suspended', false);
        $this->login('store-keeper', 'off', null, false);
        foreach (range(1, 9) as $n) $this->login('casual-worker', "worker$n", 'active');

        $this->actingAs($this->admin)->get($this->list)->assertOk()->assertSee('Accounts ('.User::count().')')->assertSee('Next ›')->assertSee('New account');
        foreach (['GONE' => 'Left the farm', 'paused' => 'Suspended', 'off' => 'Disabled', 'baf worker3' => 'Active'] as $term => $status) {
            $this->get($this->list.'?q='.urlencode($term))->assertOk()->assertSee('Accounts (1)')->assertSee('acct__status">'.$status, false);
        }
        $this->get($this->list.'?q=store+keeper')->assertSee('Accounts (1)');
        $this->get($this->list.'?q=nobody-here')->assertSee('No account matches');
    }

    public function test_the_administrator_switches_a_login_off_and_on(): void
    {
        $worker = $this->login('cashier', 'amina', 'active');
        $noStaffRecord = $this->login('read-only', 'auditor');
        $this->actingAs($this->admin);
        foreach ([$worker, $noStaffRecord] as $account) {
            $this->from($this->list.'?page=2')->post(route('executive.accounts.toggle', $account))->assertRedirect($this->list.'?page=2');
            $this->assertFalse($account->fresh()->is_active);
            $this->post(route('executive.accounts.toggle', $account))->assertSessionHasNoErrors();
            $this->assertTrue($account->fresh()->is_active);
        }
        $this->post(route('executive.accounts.toggle', $this->admin));
        $this->assertTrue($this->admin->fresh()->is_active);
    }

    public function test_someone_who_left_gets_no_login_back_by_activate_or_password_reset(): void
    {
        $left = $this->login('cashier', 'gone', 'terminated', false);
        $this->actingAs($this->admin)->post(route('executive.accounts.toggle', $left))->assertRedirect(route('employees.edit', $left->employee))->assertSessionHasErrors('status');
        $this->from($this->list)->post(route('executive.accounts.reset-password', $left))->assertSessionHas('credentials');
        $this->assertFalse($left->fresh()->is_active);
        $this->get($this->list)->assertSee('This login is still disabled');

        $left->employee->update(['status' => 'active']);
        $this->post(route('executive.accounts.toggle', $left))->assertSessionHasNoErrors();
        $this->assertTrue($left->fresh()->is_active);
    }

    public function test_only_the_administrator_gets_the_actions(): void
    {
        $worker = $this->login('cashier', 'amina', 'active');
        $this->actingAs($this->login('director', 'owner'))->get($this->list)->assertOk()->assertSee('amina')->assertDontSee('acct__toggle', false);
        $this->post(route('executive.accounts.toggle', $worker));
        $this->assertTrue($worker->fresh()->is_active);
    }
}
